#!/usr/bin/env bash

# Writes a release version into an image that is already published, without
# rebuilding it.
#
# A release tag whose commit main CI already tested is promoted: its images
# are reused, not rebuilt (see the run modes at the top of ci.yml). Those
# images were built before the tag existed, so they carry the version of the
# release before it. This script publishes the same layers with APP_VERSION
# and the OCI version label set to the tag's version.
#
# It answers only when the published image has exactly the layers of the
# source and reports the requested version, so a promoted release is still
# the image that was tested.
#
# Usage: relabel-image-version.sh <source-ref> <platform> <version> <target-tag>
#   source-ref  image pinned by digest, e.g. ghcr.io/o/r:ci-<sha>-amd64@sha256:…
#   platform    linux/amd64 or linux/arm64
#   version     MAJOR.MINOR.PATCH
#   target-tag  tag to publish under, in the repository of the source
#
# Prints the digest of the published image manifest on stdout. Build output
# goes to stderr.

set -Eeuo pipefail

fail() {
    echo "::error::$*" >&2
    exit 1
}

source_ref="${1:?source image reference required}"
platform="${2:?platform required}"
version="${3:?version required}"
target="${4:?target tag required}"

[[ "$source_ref" =~ @sha256:[0-9a-f]{64}$ ]] ||
    fail "The source image must be pinned by digest, got ${source_ref}"
[[ "$platform" =~ ^linux/(amd64|arm64)$ ]] ||
    fail "Unsupported platform ${platform}"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] ||
    fail "The version must be MAJOR.MINOR.PATCH, got ${version}"
[[ "$target" =~ ^[^@[:space:]]+:[A-Za-z0-9_][A-Za-z0-9._-]*$ ]] ||
    fail "The target must be a tag, got ${target}"

# The layers of a single-platform image, in order. An index (or an answer
# that is no manifest at all) has none and resolves to nothing.
layers_of() {
    docker buildx imagetools inspect --raw "$1" |
        jq -c 'if (.layers | type) == "array" and (.layers | length) > 0 then [.layers[].digest] else empty end'
}

source_layers="$(layers_of "$source_ref")"
[ -n "$source_layers" ] ||
    fail "${source_ref} is not a single-platform image"

metadata="$(mktemp)"
trap 'rm -f "$metadata"' EXIT

# ENV and LABEL change the image config only. No layer is added and none is
# rebuilt, so nothing runs for the target platform and no emulation is needed.
docker buildx build \
    --platform "$platform" \
    --provenance=false \
    --sbom=false \
    --build-arg "SOURCE_IMAGE=${source_ref}" \
    --build-arg "APP_VERSION=${version}" \
    --tag "$target" \
    --push \
    --metadata-file "$metadata" \
    - >&2 <<'DOCKERFILE'
ARG SOURCE_IMAGE=scratch
FROM ${SOURCE_IMAGE}
ARG APP_VERSION
ENV APP_VERSION=${APP_VERSION}
LABEL org.opencontainers.image.version=${APP_VERSION}
DOCKERFILE

digest="$(jq -r '."containerimage.digest" // ""' "$metadata")"
[[ "$digest" =~ ^sha256:[0-9a-f]{64}$ ]] ||
    fail "The build of ${target} reported no image digest"

published="${target%:*}@${digest}"

published_layers="$(layers_of "$published")"
[ "$published_layers" = "$source_layers" ] ||
    fail "${published} does not have the layers of ${source_ref}"

reported="$(
    docker buildx imagetools inspect "$published" --format '{{ json .Image }}' |
        jq -r '[.config.Env[]? | select(startswith("APP_VERSION=")) | sub("^APP_VERSION="; "")] | last // ""'
)"
[ "$reported" = "$version" ] ||
    fail "${published} reports APP_VERSION '${reported}', expected '${version}'"

printf '%s\n' "$digest"
