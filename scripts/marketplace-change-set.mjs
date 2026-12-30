#!/usr/bin/env node

// The AWS Marketplace version contract: what a version of the listing is
// called, which change set offers one built AMI as that version, and which
// older versions are closed to new buyers once it is live.
//
// It lives here rather than inline in marketplace-versions.yml because it is
// what has to stay consistent across runs, and because deciding whether a
// release is already offered was a two-line jq expression in the workflow that
// was wrong in a way no eye caught: inside `index(...)` a `.` refers to that
// filter's own input, so the interpolated title never matched, the release
// always counted as missing, and it was offered again on every run until AWS
// answered DUPLICATE_VERSION_TITLE. Here it is covered by tests.
//
// One architecture, not two: an AWS Marketplace AMI product is tied to the CPU
// architecture of the versions it has already published, and `AddInstanceTypes`
// is checked against that — so a second architecture cannot become a second
// version of this product. `Compatibility.AvailableInstanceTypes` on the
// listing offered exactly this route once, and every attempt to add a Graviton
// instance type failed on `INVALID_AMI_ARCHITECTURE`, "CPU architecture of
// latest version of the product is 'x86_64'", including from within the very
// change set that also added the arm64 version. A Graviton build would need a
// separate Marketplace listing, with its own product id — not a second
// architecture here.
//
// The architecture stays in the title regardless, because it already shipped
// that way with the first version and changing it now would only make the
// version picker inconsistent for buyers.

import { readFileSync } from 'node:fs'
import { pathToFileURL } from 'node:url'
import { resolve } from 'node:path'

// The only architecture this listing can ever offer. Kept as an array, and
// `missingArchitectures` still speaks of "architectures", so that a second
// Marketplace product for another architecture could reuse this contract by
// pointing at its own product id rather than by changing this file.
export const ARCHITECTURES = ['x86_64']

export const versionTitle = (version, architecture) => {
  if (!ARCHITECTURES.includes(architecture)) {
    throw new Error(
      `unknown architecture ${JSON.stringify(architecture)}, expected one of ${ARCHITECTURES.join(', ')}`
    )
  }
  return `${version} (${architecture})`
}

// Mirrors deploy/aws/packer/synaplan.pkr.hcl's source_ami_filter and
// deploy/aws/scripts/harden.sh: Amazon Linux 2023, ec2-user, sshd listening but
// password and root login refused.
const AMI_SOURCE = {
  UserName: 'ec2-user',
  ScanningPort: 22,
  OperatingSystemName: 'AMAZONLINUX',
  OperatingSystemVersion: '2023',
}

const USAGE_INSTRUCTIONS = [
  'Launch the instance, then open https://<public IP or your domain>.',
  'Sign in with the administrator address shown in the CloudFormation outputs;',
  'the single-use password is stored in SSM Parameter Store under',
  '/synaplan/<instance-id>/admin-password and must be replaced at first sign-in.',
  'Add an AI provider key under Admin, AI Providers.',
  'Full guide: https://github.com/metadist/synaplan/blob/main/deploy/aws/README.md',
].join(' ')

// The listing is reachable over both, because the instance redirects plain HTTP
// to HTTPS and issues its own certificate on first boot.
const SECURITY_GROUPS = [
  { IpProtocol: 'tcp', FromPort: 443, ToPort: 443, IpRanges: ['0.0.0.0/0'] },
  { IpProtocol: 'tcp', FromPort: 80, ToPort: 80, IpRanges: ['0.0.0.0/0'] },
]

export const buildChangeSet = ({
  product,
  version,
  architecture,
  ami,
  role,
  instanceType,
  releaseUrl,
}) => {
  const missing = Object.entries({
    product,
    version,
    architecture,
    ami,
    role,
    instanceType,
  })
    .filter(([, value]) => !value)
    .map(([name]) => name)
  if (missing.length > 0) {
    throw new Error(`missing: ${missing.join(', ')}`)
  }

  // Throws on an architecture that has no name, before anything is sent.
  const title = versionTitle(version, architecture)

  const notes = releaseUrl
    ? `Synaplan ${version}. Release notes: ${releaseUrl}`
    : `Synaplan ${version}.`

  return [
    {
      ChangeType: 'AddDeliveryOptions',
      Entity: { Identifier: product, Type: 'AmiProduct@1.0' },
      DetailsDocument: {
        Version: { VersionTitle: title, ReleaseNotes: notes },
        DeliveryOptions: [
          {
            Details: {
              AmiDeliveryOptionDetails: {
                AmiSource: { AmiId: ami, AccessRoleArn: role, ...AMI_SOURCE },
                UsageInstructions: USAGE_INSTRUCTIONS,
                RecommendedInstanceType: instanceType,
                SecurityGroups: SECURITY_GROUPS,
              },
            },
          },
        ],
      },
    },
  ]
}

// Matched by shape rather than compared for equality: only the release at the
// front and the architecture at the back are load-bearing, and anything between
// them is prose a title could carry without ceasing to be this release.
//
// The lookahead after the release is what keeps 4.4.3 apart from 4.4.30, from
// 4.4.3.1 and from 4.4.3-rc1, and the anchor keeps it apart from 14.4.3. A word
// boundary was not enough there: it also ends a release in front of a dot, so
// 4.4 passed for 4.4.3.
const titlePattern = (version, architecture) => {
  const escaped = version.replaceAll(/[.*+?^${}()|[\]\\]/g, '\\$&')
  return new RegExp(`^${escaped}(?![\\w.+-]).*\\(${architecture}\\)$`)
}

// Which architectures of a release the listing has not been offered yet — in
// practice at most `['x86_64']`, since that is the only entry in
// `ARCHITECTURES`, but the plural stays: `known` already carries titles from
// every architecture a listing could ever have offered.
//
// `known` is every version title the listing shows plus every one that has been
// sent to it, including the titles of submissions that failed. A failed version
// counts as offered on purpose: AWS fails one because it found something in the
// image, so the same image fails again, and retrying it hourly would only repeat
// a rejection somebody has already read.
export const missingArchitectures = (version, known = []) => {
  if (!version) {
    throw new Error('missing: version')
  }
  if (!Array.isArray(known)) {
    throw new Error('known must be an array of version titles')
  }

  return ARCHITECTURES.filter((architecture) => {
    const offered = titlePattern(version, architecture)
    return !known.some((title) => offered.test(title))
  })
}

// How many versions stay open to new buyers: the release the catalog pins, and
// nothing older. One, because an AMI is as old as its build — every older
// version keeps collecting operating system findings it can never fix, and AWS
// restricts the whole product when old versions with open findings stay public.
// A restricted version keeps working for everyone who already subscribed, so a
// larger number here buys new buyers nothing but an image with known findings.
export const PUBLIC_VERSIONS_KEPT = 1

const PUBLIC = 'Public'

const publicOptionIds = (entry) =>
  (Array.isArray(entry?.DeliveryOptions) ? entry.DeliveryOptions : [])
    .filter((option) => option?.Visibility === PUBLIC && typeof option.Id === 'string' && option.Id)
    .map((option) => option.Id)

// AWS accepts at most this many delivery option ids in one
// `RestrictDeliveryOptions` change and rejects a longer list outright
// (ValidationException: "must have at most 50 elements"). The first restriction
// of this listing named 60 and failed every hour until it was sent by hand.
export const RESTRICT_DELIVERY_OPTIONS_MAX = 50

// Which versions of the listing to close to new buyers, given the entity
// document `describe-entity` returns and the release the catalog pins.
//
// Everything older than the anchor is restricted. The anchor is the pinned
// release when it is public on the listing (`live`). When it is not, the anchor
// is the newest public version: a pinned release whose image failed its smoke
// test never reaches the listing, and waiting for it left every old version
// public beside the one that had replaced them. The anchor itself always stays,
// so the listing never loses its last public version, which AWS refuses anyway
// (ALL_DELIVERY_OPTIONS_RESTRICTED).
//
// Older means created before the anchor was, by the listing's own
// CreationDate, not by comparing version numbers, which a title edited in the
// Management Portal need not carry. A version created after the anchor is left
// alone, and so is one whose date cannot be read.
//
// Only delivery options that are `Public` are named. AWS rejects the whole
// change set for one that is not (INVALID_DELIVERY_OPTION), and an option the
// owner limited by hand is the owner's decision.
//
// `versions` is one batch, oldest first, of whole versions whose ids together
// fit one change; `remaining` counts the versions left for later runs.
export const versionsToRestrict = (
  entity,
  version,
  kept = PUBLIC_VERSIONS_KEPT,
  limit = RESTRICT_DELIVERY_OPTIONS_MAX
) => {
  if (!version) {
    throw new Error('missing: version')
  }
  if (!Array.isArray(entity?.Versions)) {
    throw new Error('the entity document has no Versions array')
  }
  if (!Number.isInteger(kept) || kept < 1) {
    throw new Error('at least one version stays public')
  }
  if (!Number.isInteger(limit) || limit < 1) {
    throw new Error('a change names at least one delivery option')
  }

  const dated = entity.Versions.map((entry) => ({
    title: String(entry?.VersionTitle ?? ''),
    created: Date.parse(entry?.CreationDate ?? ''),
    deliveryOptionIds: publicOptionIds(entry),
  }))
    .filter((entry) => entry.deliveryOptionIds.length > 0 && !Number.isNaN(entry.created))
    .sort((a, b) => a.created - b.created)

  if (dated.length === 0) {
    return { live: false, anchor: null, versions: [], remaining: 0 }
  }

  const patterns = ARCHITECTURES.map((architecture) => titlePattern(version, architecture))
  // The earliest, should a release ever be on the listing twice: everything
  // from there on stays.
  const pinned = dated.find((entry) => patterns.some((pattern) => pattern.test(entry.title)))
  const anchor = pinned ?? dated[dated.length - 1]

  const older = dated.filter((entry) => entry.created < anchor.created)
  // The newest `kept - 1` of the older ones stay public beside the anchor.
  const due = older.slice(0, Math.max(0, older.length - (kept - 1)))

  const versions = []
  let ids = 0
  for (const { title, deliveryOptionIds } of due) {
    if (deliveryOptionIds.length > limit) {
      throw new Error(`${title} has more delivery options than one change may name`)
    }
    if (ids + deliveryOptionIds.length > limit) {
      break
    }
    ids += deliveryOptionIds.length
    versions.push({ title, deliveryOptionIds })
  }

  return {
    live: pinned !== undefined,
    anchor: anchor.title,
    versions,
    remaining: due.length - versions.length,
  }
}

// One change per batch. `RestrictDeliveryOptions` takes the delivery option
// ids of several versions, up to RESTRICT_DELIVERY_OPTIONS_MAX, and a single
// change keeps the rule of one change set in flight per product.
export const buildRestrictChangeSet = ({ product, deliveryOptionIds }) => {
  if (!product) {
    throw new Error('missing: product')
  }
  if (!Array.isArray(deliveryOptionIds) || deliveryOptionIds.length === 0) {
    throw new Error('missing: deliveryOptionIds')
  }

  const unique = [...new Set(deliveryOptionIds)]
  if (unique.length > RESTRICT_DELIVERY_OPTIONS_MAX) {
    throw new Error(
      `one change names at most ${RESTRICT_DELIVERY_OPTIONS_MAX} delivery options, got ${unique.length}`
    )
  }

  return [
    {
      ChangeType: 'RestrictDeliveryOptions',
      Entity: { Identifier: product, Type: 'AmiProduct@1.0' },
      DetailsDocument: { DeliveryOptionIds: unique },
    },
  ]
}

const readOption = (arguments_, name) => {
  const index = arguments_.indexOf(name)
  return index === -1 ? null : (arguments_[index + 1] ?? null)
}

export const runCli = (arguments_ = []) => {
  const [command, ...options] = arguments_

  if (command === 'missing') {
    const known = JSON.parse(readOption(options, '--known') ?? '[]')
    // Space separated, because the caller is a shell that walks it word by word.
    return `${missingArchitectures(readOption(options, '--version'), known).join(' ')}\n`
  }

  if (command === 'restrict') {
    // From a file, not an argument: the entity document of a listing with
    // dozens of versions is larger than one argument may be.
    const file = readOption(options, '--entity-file')
    if (!file) {
      throw new Error('missing: entity-file')
    }
    const { live, anchor, versions, remaining } = versionsToRestrict(
      JSON.parse(readFileSync(file, 'utf8')),
      readOption(options, '--version')
    )
    const deliveryOptionIds = versions.flatMap((entry) => entry.deliveryOptionIds)
    const changeSet =
      deliveryOptionIds.length > 0
        ? buildRestrictChangeSet({
            product: readOption(options, '--product'),
            deliveryOptionIds,
          })
        : []
    const titles = versions.map((entry) => entry.title)
    return `${JSON.stringify({ live, anchor, titles, remaining, changeSet })}\n`
  }

  if (command !== 'change-set') {
    throw new Error(
      `unknown command ${JSON.stringify(command ?? '')}, expected change-set, missing or restrict`
    )
  }

  const changeSet = buildChangeSet({
    product: readOption(options, '--product'),
    version: readOption(options, '--version'),
    architecture: readOption(options, '--architecture'),
    ami: readOption(options, '--ami'),
    role: readOption(options, '--role'),
    instanceType: readOption(options, '--instance-type'),
    releaseUrl: readOption(options, '--release-url') ?? '',
  })

  return `${JSON.stringify(changeSet)}\n`
}

if (process.argv[1] && pathToFileURL(resolve(process.argv[1])).href === import.meta.url) {
  try {
    process.stdout.write(runCli(process.argv.slice(2)))
  } catch (error) {
    process.stderr.write(`${error.message}\n`)
    process.exitCode = 1
  }
}
