#!/usr/bin/env bash
# Prints the Go release line an image is built with, in the form setup-go
# takes (1.27.x). A Go sidecar's job reads it, so the tests run on the Go
# that ships.
#
#   dockerfile-go-version.sh [--image] <Dockerfile> [stage]
#
# Reads the `FROM golang:<major>.<minor>…` lines. With a stage name, only the
# line that ends in `AS <stage>` counts. No such line, or lines that name
# different releases, is an error: the job stops before it tests on a guessed
# Go.
#
# With --image it prints the image itself, as the line names it, digest
# included. The advisory check scans in that image, so it sees the Go patch
# that ships. An image without a digest, or two different ones, is an error.
set -euo pipefail

want="version"
if [ "${1:-}" = "--image" ]; then
  want="image"
  shift
fi

dockerfile="${1:-}"
stage="${2:-}"

if [ -z "$dockerfile" ] || [ "$#" -gt 2 ]; then
  echo "usage: dockerfile-go-version.sh [--image] <Dockerfile> [stage]" >&2
  exit 2
fi
if [ ! -f "$dockerfile" ]; then
  echo "dockerfile-go-version: ${dockerfile} is not a file" >&2
  exit 2
fi

found="$(
  awk -v stage="$stage" '
    toupper($1) == "FROM" {
      image = ""
      name = ""
      for (i = 2; i <= NF; i++) {
        if ($i ~ /^--/) continue
        if (image == "") { image = $i; continue }
        if (toupper($i) == "AS" && i < NF) name = $(i + 1)
      }
      if (stage != "" && tolower(name) != tolower(stage)) next
      if (match(image, /(^|\/)golang:[0-9]+\.[0-9]+/)) {
        version = substr(image, RSTART, RLENGTH)
        sub(/^.*golang:/, "", version)
        print version "\t" image
      }
    }
  ' "$dockerfile"
)"
versions="$(printf '%s\n' "$found" | cut -f1 | sed '/^$/d' | sort -u)"

where="$dockerfile"
if [ -n "$stage" ]; then
  where="stage ${stage} of ${dockerfile}"
fi

if [ -z "$versions" ]; then
  echo "dockerfile-go-version: no golang image in ${where}" >&2
  exit 1
fi
if [ "$(printf '%s\n' "$versions" | wc -l)" -ne 1 ]; then
  echo "dockerfile-go-version: ${where} builds with more than one Go release: $(printf '%s' "$versions" | tr '\n' ' ')" >&2
  exit 1
fi

if [ "$want" = "version" ]; then
  printf '%s.x\n' "$versions"
  exit 0
fi

images="$(printf '%s\n' "$found" | cut -f2 | sed '/^$/d' | sort -u)"
if [ "$(printf '%s\n' "$images" | wc -l)" -ne 1 ]; then
  echo "dockerfile-go-version: ${where} builds with more than one golang image: $(printf '%s' "$images" | tr '\n' ' ')" >&2
  exit 1
fi
if ! printf '%s\n' "$images" | grep -Eq '@sha256:[0-9a-f]{64}$'; then
  echo "dockerfile-go-version: the golang image in ${where} is not pinned by digest: ${images}" >&2
  exit 1
fi

printf '%s\n' "$images"
