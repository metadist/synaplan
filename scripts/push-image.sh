#!/usr/bin/env bash

# Pushes a local image tag and prints the digest of what was pushed, once the
# registry serves it.
#
# Usage: push-image.sh <image-ref>
#
# GHCR fails in two ways here, and neither says anything about the image:
#
#   - A push breaks off ("unknown blob", "EOF"). Layers that already landed
#     stay in the registry, so a later attempt mounts them and finishes.
#   - A push succeeds, and the registry answers "not found" for the new image
#     for a moment. Five runs on main went red on that in December 2026, each
#     with the image in place.
#
# The digest is the one `docker push` reports, not a lookup of the tag: on a
# re-run of a job the tag already exists, and a cached answer would name the
# image of the earlier attempt.

set -Eeuo pipefail

image="${1:?image reference required}"

max_attempts=3
retry_delay_seconds="${PUSH_RETRY_DELAY_SECONDS:-10}"

# Where the lag could be measured, in the job that publishes the multi-arch
# tags, it stayed under ten seconds. The ceiling only exists so a registry that
# never serves the image fails the build instead of hanging on it.
timeout_seconds="${PUSHED_IMAGE_TIMEOUT_SECONDS:-60}"
poll_interval_seconds="${PUSHED_IMAGE_POLL_INTERVAL_SECONDS:-2}"

# stdout carries the digest only, so everything docker prints goes to stderr.
push_log="$(mktemp)"
trap 'rm -f "$push_log"' EXIT

attempt=1
until docker push "$image" | tee "$push_log" >&2; do
    if ((attempt >= max_attempts)); then
        echo "::error::docker push of ${image} failed after ${max_attempts} attempts" >&2
        exit 1
    fi
    echo "docker push failed (attempt ${attempt}/${max_attempts}), retrying..." >&2
    sleep $((attempt * retry_delay_seconds))
    attempt=$((attempt + 1))
done

digest="$(sed -nE 's/^.*: digest: (sha256:[0-9a-f]{64}) size: [0-9]+[[:space:]]*$/\1/p' "$push_log")"
[[ "$digest" =~ ^sha256:[0-9a-f]{64}$ ]] || {
    echo "::error::docker push of ${image} reported no single digest" >&2
    exit 1
}

# By digest, because that is how the manifest job reads the image.
pushed="${image%:*}@${digest}"
deadline=$((SECONDS + timeout_seconds))
announced_wait=false

until answer="$(docker buildx imagetools inspect --raw "$pushed" 2>&1 >/dev/null)"; do
    if ((SECONDS >= deadline)); then
        echo "::error::${pushed} was pushed, but the registry does not serve it after ${timeout_seconds}s: ${answer}" >&2
        exit 1
    fi
    if [[ "$announced_wait" == false ]]; then
        echo "The registry does not serve ${pushed} yet; waiting up to ${timeout_seconds}s" >&2
        announced_wait=true
    fi
    sleep "$poll_interval_seconds"
done

printf '%s\n' "$digest"
