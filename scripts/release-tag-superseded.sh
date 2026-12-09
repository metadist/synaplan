#!/usr/bin/env bash

# Answers whether a mutable release tag already holds an image built from a
# commit that is newer than the one this run built.
#
# Usage: release-tag-superseded.sh <image-ref> <commit-sha>
# Prints `true` or `false`. Needs GITHUB_REPOSITORY and a token for `gh`.
#
# Two pushes to main that land seconds apart run two workflows side by side,
# and the one that finishes last moves `latest`. Nothing makes that the newer
# commit: the older run can publish after the newer one and turn `latest`
# back. The publish job asks this script first and leaves the tag alone when
# the answer is `true`.
#
# `true` needs proof: the tag's image carries one revision label, and GitHub
# says that revision is ahead of this commit. Every doubt — no such tag, no
# label, two platforms that disagree, an API error, a diverged history —
# answers `false`, so the run publishes exactly as it did before.

set -Eeuo pipefail

image="${1:?image reference required}"
commit="${2:?commit sha required}"
repository="${GITHUB_REPOSITORY:?GITHUB_REPOSITORY required}"

revision="$(
    docker buildx imagetools inspect "$image" --format '{{json .Image}}' 2>/dev/null |
        jq -r '
            [.. | objects | .Labels? | objects
                | .["org.opencontainers.image.revision"]? | strings]
            | unique
            | if length == 1 then .[0] else "" end
        ' 2>/dev/null || true
)"

if ! [[ "$revision" =~ ^[0-9a-f]{40}$ ]] || [ "$revision" = "$commit" ]; then
    echo false
    exit 0
fi

# `status` describes the head (the tag's revision) relative to the base (this
# commit): only `ahead` means every commit of this run is already contained.
# A failed call still prints the error body, whose own `status` field would be
# read here, so its output counts only when the call succeeded.
status=""
if answer="$(gh api "repos/${repository}/compare/${commit}...${revision}" --jq .status 2>/dev/null)"; then
    status="$answer"
fi

if [ "$status" = ahead ]; then
    echo true
else
    echo false
fi
