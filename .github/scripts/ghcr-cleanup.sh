#!/usr/bin/env bash
# Deletes GHCR image tags together with their platform manifests and attestations.
#
# Usage: ghcr-cleanup.sh <tag> [<tag> ...]
#
# Required env: GH_TOKEN, OWNER, PACKAGE, IMAGE (e.g. ghcr.io/owner/repo)
# Optional env: DRY_RUN=true
set -euo pipefail

: "${OWNER:?}" "${PACKAGE:?}" "${IMAGE:?}"

# Packages may belong to a user or an organisation.
if [ "$(gh api "/users/${OWNER}" --jq .type)" = "Organization" ]; then
  API="/orgs/${OWNER}/packages/container/${PACKAGE}/versions"
else
  API="/users/${OWNER}/packages/container/${PACKAGE}/versions"
fi

# Never delete releases (and their 1.2 / 1 aliases), latest or the long-lived branches.
PROTECTED=$(
  printf '%s\n' latest main beta
  gh api --paginate "/repos/${OWNER}/${PACKAGE}/releases?per_page=100" --jq '.[].tag_name'
)

VERSIONS=$(gh api --paginate "${API}?per_page=100" \
  --jq '.[] | {id, digest: .name, tags: .metadata.container.tags}' | jq -s .)

# Digests of a manifest list's children (platform images + attestations).
children() {
  docker buildx imagetools inspect --raw "${IMAGE}@$1" 2>/dev/null \
    | jq -r '.manifests[]?.digest' || true
}

delete_version() {
  echo "  delete version $1 ($2)"
  if [ "${DRY_RUN:-false}" != "true" ]; then
    gh api --method DELETE "${API}/$1" --silent
  fi
}

for TAG in "$@"; do
  echo "Tag '${TAG}':"
  if grep -qxF "$TAG" <<<"$PROTECTED" || [[ "$TAG" =~ ^v?[0-9]+(\.[0-9]+){0,2}([-+].*)?$ ]]; then
    echo "  protected (release, latest, main or beta), skipping"
    continue
  fi

  VERSION=$(jq -c --arg t "$TAG" '.[] | select(.tags | index($t))' <<<"$VERSIONS")
  if [ -z "$VERSION" ]; then
    echo "  not found, skipping"
    continue
  fi

  if [ "$(jq '.tags | length' <<<"$VERSION")" -gt 1 ]; then
    echo "  also tagged as $(jq -r '.tags | join(", ")' <<<"$VERSION"), skipping"
    continue
  fi

  DIGEST=$(jq -r .digest <<<"$VERSION")

  # Children still referenced by any other tag must survive.
  KEEP=$(jq -r --arg d "$DIGEST" '.[] | select((.tags | length) > 0 and .digest != $d) | .digest' <<<"$VERSIONS" \
    | while read -r other; do children "$other"; done | sort -u)

  for CHILD in $(children "$DIGEST"); do
    if grep -qxF "$CHILD" <<<"$KEEP"; then
      echo "  child ${CHILD} is shared with another tag, keeping"
      continue
    fi
    ID=$(jq -r --arg d "$CHILD" '.[] | select(.digest == $d) | .id' <<<"$VERSIONS")
    [ -n "$ID" ] && delete_version "$ID" "$CHILD"
  done

  delete_version "$(jq -r .id <<<"$VERSION")" "$DIGEST"
done
