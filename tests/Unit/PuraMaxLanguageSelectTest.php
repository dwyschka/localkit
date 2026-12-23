<?php

namespace Tests\Unit;

use App\Homeassistant\Select;
use App\Petkit\Devices\PuraMax\Configuration;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The Pura Max `language` select translates the setting twice: `valueTemplate`
 * turns the stored locale into the label Home Assistant shows, and
 * `commandTemplate` turns the chosen label back into a locale for the device.
 * Those two have to be inverses, or choosing a language stores something that
 * does not come back as the language you picked.
 *
 * They were not. The command template sent `js_JP` for Japanese while the
 * state template compared against `ja_JP`. `js` is not a language code -
 * Javanese is `jv`, Japanese is `ja` - so it is a typo, and the panel agrees:
 * `PuraMax/UI.php` and `PurobotMax/UI.php` both use `'ja_JP' => 'Japanese'`.
 * Selecting Japanese therefore stored a locale no branch recognised, and the
 * select fell back to its `else`, French.
 *
 * The test parses the templates instead of rendering them: this project ships
 * no Twig (or Jinja), and both templates are fixed-shape if/elif/else blocks
 * written by hand, so a regex over those blocks asserts the mapping itself.
 */
class PuraMaxLanguageSelectTest extends TestCase
{
    private const PROPERTY = 'language';

    private function languageSelect(): Select
    {
        $r = new ReflectionClass(Configuration::class);

        foreach ($r->getProperties() as $property) {
            if ($property->getName() !== self::PROPERTY) {
                continue;
            }

            foreach ($property->getAttributes() as $attribute) {
                $instance = $attribute->newInstance();

                if ($instance instanceof Select) {
                    return $instance;
                }
            }
        }

        $this->fail('PuraMax Configuration has no #[Select] on $' . self::PROPERTY);
    }

    /**
     * The labels Home Assistant shows, as the attribute declares them.
     *
     * @return list<string>
     */
    private function options(Select $select): array
    {
        $options = array_values(array_map('strval', $select->options));

        $this->assertNotEmpty(
            $options,
            'The language select declares no options, so no label can be mapped'
        );

        return $options;
    }

    /**
     * Parse the `{% if <expr> == "<value>" %}` / `{% elif ... %}` / `{% else %}`
     * branches of a template into compared-literal => branch body.
     *
     * Both templates compare against a quoted string here, unlike the `unit`
     * select whose state template compares against a bare integer.
     *
     * @return array<string, string> literal (or 'else') => body
     */
    private function parseBranches(string $template, string $comparison): array
    {
        $branches = [];

        preg_match_all(
            '/\{%\s*(?:el)?if\s+(?<expr>[^%]+?)\s*==\s*"(?<value>[^"]*)"\s*%\}(?<body>.*?)'
            . '(?=\{%\s*(?:el)?if\s|\{%\s*else\s*%\}|\{%\s*endif\s*%\})/s',
            $template,
            $matches,
            PREG_SET_ORDER
        );

        foreach ($matches as $match) {
            if (trim($match['expr']) !== $comparison) {
                continue;
            }

            $branches[$match['value']] = trim($match['body']);
        }

        if (preg_match('/\{%\s*else\s*%\}(.*?)\{%\s*endif\s*%\}/s', $template, $else)) {
            $branches['else'] = trim($else[1]);
        }

        return $branches;
    }

    /**
     * `valueTemplate` maps a stored locale onto the label it renders as.
     *
     * @return array<string, string>
     */
    private function stateMap(Select $select): array
    {
        $this->assertNotNull($select->valueTemplate, 'The language select has no valueTemplate');

        return $this->parseBranches(
            $select->valueTemplate,
            'value_json.settings.' . self::PROPERTY
        );
    }

    /**
     * `commandTemplate` maps a chosen label onto the locale sent to the device.
     *
     * A label without its own branch falls through to the `else` block, so the
     * mapping is resolved for every option the attribute declares.
     *
     * @return array<string, string> label => locale
     */
    private function commandMap(Select $select): array
    {
        $this->assertNotNull($select->commandTemplate, 'The language select has no commandTemplate');

        $branches = $this->parseBranches($select->commandTemplate, 'value');
        $map = [];

        foreach ($this->options($select) as $label) {
            $body = $branches[$label] ?? $branches['else'] ?? null;

            $this->assertNotNull(
                $body,
                sprintf(
                    "Choosing '%s' sends nothing: the command template has neither a branch "
                    . 'for it nor an else block',
                    $label
                )
            );

            $this->assertSame(
                1,
                preg_match('/"language"\s*:\s*"([^"]+)"/', $body, $sent),
                sprintf("The command template's '%s' branch does not send a string locale", $label)
            );

            $map[$label] = $sent[1];
        }

        return $map;
    }

    /**
     * Choosing a label must store a locale that renders back as that label.
     *
     * This is what catches the typo, and it also catches an option added to
     * `options:` without the templates being extended: the new label falls
     * through to the `else` locale, which renders as French.
     */
    public function test_the_state_and_command_templates_are_inverses(): void
    {
        $select = $this->languageSelect();
        $state = $this->stateMap($select);
        $command = $this->commandMap($select);

        foreach ($this->options($select) as $label) {
            $stored = $command[$label];

            $rendered = $state[$stored] ?? $state['else'] ?? null;

            $this->assertSame(
                $label,
                $rendered,
                sprintf(
                    "Choosing '%s' sends '%s', which the state template renders as '%s' - "
                    . 'the command and state templates disagree, so the setting flips back',
                    $label,
                    $stored,
                    (string) $rendered
                )
            );
        }
    }

    /**
     * Two labels must never store the same locale: that would make one of them
     * unreachable, and is the signature of a forgotten branch.
     */
    public function test_every_option_stores_its_own_locale(): void
    {
        $command = $this->commandMap($this->languageSelect());

        $this->assertSame(
            array_values($command),
            array_values(array_unique($command)),
            'Two language options send the same locale, so one of them cannot be selected'
        );
    }

    /**
     * Every locale the state template compares against must be renderable, and
     * Japanese specifically must be `ja_JP` - `js` is not a language code.
     */
    public function test_japanese_is_sent_as_ja_JP(): void
    {
        $command = $this->commandMap($this->languageSelect());

        $this->assertSame(
            'ja_JP',
            $command['Japanese'] ?? null,
            "Japanese must be sent as 'ja_JP' - 'js' is not a language code"
        );
    }
}
