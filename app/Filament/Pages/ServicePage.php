<?php

namespace App\Filament\Pages;

use Filament\Actions\Action;
use App\Management\S6;

use App\Models\Service;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class ServicePage extends Page implements HasTable
{
    Use InteractsWithTable;
    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-rocket-launch';

    protected string $view = 'filament.pages.service-page';

    protected static string | \UnitEnum | null $navigationGroup = 'System';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Services';

    public function table(Table $table): Table
    {

        return $table
            ->query(Service::query())
            ->columns([
                TextColumn::make('name')
                    ->label('Service')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('statename')
                    ->label('Status')
                    ->badge()
                    ->color(fn(string $state): string => match ($state) {
                        'RUNNING' => 'success',
                        'EXITED' => 'danger',
                        'STOPPED' => 'warning',
                        default => 'gray',
                    })
                    ->sortable(),

            ])
            ->recordActions([
                Action::make('log')
                    ->icon('heroicon-o-document-text')
                    ->color('gray')
                    ->modalHeading(fn(Service $record) => $record['name'])
                    ->modalDescription('Last 200 lines, refreshed every 5 seconds.')
                    ->modalWidth(Width::FiveExtraLarge)
                    ->modalContent(fn(Service $record) => view('filament.pages.service-log', [
                        'service' => $record['name'],
                        'log' => app(S6::class)->getLogs($record['name']),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),

                Action::make('stop')
                    ->icon('heroicon-o-stop')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn(Service $record) => $record['statename'] === 'RUNNING' )
                    ->action(function (Service $record) {
                        app(S6::class)->stop($record['name']);

                        Notification::make()
                            ->success()
                            ->title('Service stopped')
                            ->body("{$record['name']} has been stopped")
                            ->send();
                    }),

                Action::make('start')
                    ->icon('heroicon-o-play')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn(Service $record) => $record['statename'] !== 'RUNNING' )
                    ->action(function (Service $record) {
                        app(S6::class)->start($record['name']);

                        Notification::make()
                            ->success()
                            ->title('Service started')
                            ->send();
                    }),

                Action::make('restart')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn(Service $record) => $record['statename'] === 'RUNNING' )
                    ->action(function (Service $record) {
                        app(S6::class)->restart($record['name']);

                        Notification::make()
                            ->success()
                            ->title('Service restarted')
                            ->send();
                    }),
            ])
            ->poll('5s') // Auto-refresh every 5 seconds
            ->paginated(false);

    }


}
