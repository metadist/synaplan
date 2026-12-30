import assert from 'node:assert/strict'
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import test from 'node:test'

import {
  ARCHITECTURES,
  PUBLIC_VERSIONS_KEPT,
  RESTRICT_DELIVERY_OPTIONS_MAX,
  buildChangeSet,
  buildRestrictChangeSet,
  missingArchitectures,
  runCli,
  versionTitle,
  versionsToRestrict,
} from '../scripts/marketplace-change-set.mjs'

const options = (overrides = {}) => ({
  product: 'prod-example',
  version: '4.4.3',
  architecture: 'x86_64',
  ami: 'ami-0123456789abcdef0',
  role: 'arn:aws:iam::123456789012:role/synaplan-marketplace-ingestion',
  instanceType: 'c7i.xlarge',
  releaseUrl: 'https://github.com/metadist/synaplan/releases/tag/v4.4.3',
  ...overrides,
})

const details = (overrides) => buildChangeSet(options(overrides))[0].DetailsDocument

test('offers the AMI as one version of the listing', () => {
  const [change] = buildChangeSet(options())

  assert.equal(change.ChangeType, 'AddDeliveryOptions')
  assert.deepEqual(change.Entity, {
    Identifier: 'prod-example',
    Type: 'AmiProduct@1.0',
  })

  const source =
    change.DetailsDocument.DeliveryOptions[0].Details.AmiDeliveryOptionDetails.AmiSource
  assert.equal(source.AmiId, 'ami-0123456789abcdef0')
  assert.equal(source.AccessRoleArn, options().role)
  assert.equal(source.UserName, 'ec2-user')
  assert.equal(source.OperatingSystemName, 'AMAZONLINUX')
})

// The architecture stays in the title even though there is only ever one: it
// already shipped that way in the first published version, and dropping it now
// would make the version picker inconsistent for buyers, not simpler.
test('titles a version by release and architecture', () => {
  assert.equal(versionTitle('4.4.3', 'x86_64'), '4.4.3 (x86_64)')
  assert.equal(details().Version.VersionTitle, '4.4.3 (x86_64)')
})

// The listing decides which instance types it offers, so the recommendation has
// to come from there. Inventing one here cost a rejected submission:
// RECOMMENDED_INSTANCE_TYPE_NOT_AVAILABLE, hours after the fact.
test('recommends the instance type it was given', () => {
  const recommended = (overrides) =>
    details(overrides).DeliveryOptions[0].Details.AmiDeliveryOptionDetails.RecommendedInstanceType

  assert.equal(recommended({ instanceType: 'm7i.2xlarge' }), 'm7i.2xlarge')
  assert.equal(recommended({ instanceType: 'c7i.xlarge' }), 'c7i.xlarge')
  assert.throws(() => buildChangeSet(options({ instanceType: '' })), /missing: instanceType/)
})

test('links the release notes, and stays valid without them', () => {
  assert.match(details().Version.ReleaseNotes, /releases\/tag\/v4\.4\.3$/)
  assert.equal(details({ releaseUrl: '' }).Version.ReleaseNotes, 'Synaplan 4.4.3.')
})

// An AWS Marketplace AMI product is tied to one CPU architecture, checked
// against the architecture of the versions it has already published — arm64
// cannot become a second version of this listing. Offering it would need a
// separate listing, with its own product id, not a second architecture here.
test('offers only the architecture the listing was built for', () => {
  assert.throws(() => buildChangeSet(options({ architecture: 'arm64' })), /unknown architecture/)
  assert.deepEqual(ARCHITECTURES, ['x86_64'])
})

test('refuses to build a change set with a missing field', () => {
  assert.throws(() => buildChangeSet(options({ ami: '' })), /missing: ami/)
  assert.throws(() => buildChangeSet(options({ product: '', role: '' })), /missing: product, role/)
})

// This is what a jq expression in the workflow got wrong: it compared against
// nothing at all, so it always answered "missing", and the release run kept
// offering a version the listing already had.
test('recognises a release the listing has already been offered', () => {
  assert.deepEqual(missingArchitectures('4.4.3', []), ['x86_64'])
  assert.deepEqual(missingArchitectures('4.4.3', ['4.2.4', versionTitle('4.4.3', 'x86_64')]), [])
})

// A title edited in the Management Portal must not be offered a second time.
// Only the release at the front and the architecture at the back are matched,
// so anything between them is prose.
test('recognises a title that carries prose between the two', () => {
  assert.deepEqual(missingArchitectures('4.4.3', ['4.4.3 - Intel or AMD (x86_64)']), [])
  assert.deepEqual(missingArchitectures('4.4.3', ['4.4.3 LTS (x86_64)']), [])
})

// A release is not the one before it, and a title that merely contains the
// version is not that version.
test('does not confuse one release with another', () => {
  assert.deepEqual(missingArchitectures('4.4.3', ['4.4.2 (x86_64)']), ['x86_64'])
  assert.deepEqual(missingArchitectures('4.4.3', ['14.4.3 (x86_64)', '4.4.30 (x86_64)']), [
    'x86_64',
  ])
  assert.deepEqual(missingArchitectures('4.4', ['4.4.3 (x86_64)']), ['x86_64'])
  assert.deepEqual(missingArchitectures('4.4.3', ['4.4.3.1 (x86_64)', '4.4.3-rc1 (x86_64)']), [
    'x86_64',
  ])
})

test('refuses to decide without a release', () => {
  assert.throws(() => missingArchitectures('', ['4.4.3 (x86_64)']), /missing: version/)
  assert.throws(() => missingArchitectures('4.4.3', 'not an array'), /must be an array/)
})

test('prints the missing architecture for a shell to walk', () => {
  assert.equal(runCli(['missing', '--version', '4.4.3', '--known', '["4.4.3 (x86_64)"]']), '\n')
  assert.equal(runCli(['missing', '--version', '4.4.3']), 'x86_64\n')
})

test('refuses to title a version for an architecture it has no name for', () => {
  assert.throws(() => versionTitle('4.4.3', 'riscv64'), /unknown architecture/)
})

test('refuses a command it does not know', () => {
  assert.throws(() => runCli([]), /expected change-set, missing or restrict/)
  assert.throws(() => runCli(['submit']), /expected change-set, missing or restrict/)
})

test('prints the change set as one JSON document', () => {
  const output = runCli([
    'change-set',
    '--product',
    'prod-example',
    '--version',
    '4.4.3',
    '--architecture',
    'x86_64',
    '--ami',
    'ami-0123456789abcdef0',
    '--role',
    'arn:aws:iam::123456789012:role/ingestion',
    '--instance-type',
    'c7i.xlarge',
  ])

  const parsed = JSON.parse(output)
  assert.equal(parsed.length, 1)
  assert.equal(parsed[0].DetailsDocument.Version.VersionTitle, '4.4.3 (x86_64)')
})

// The listing as `describe-entity` returns it, reduced to what the decision
// reads. The first version predates the title convention and carries two
// delivery options, exactly like the real one.
const listed = (title, created, options = [['opt-' + title, 'Public']]) => ({
  Id: `version-${title}`,
  VersionTitle: title,
  CreationDate: created,
  DeliveryOptions: options.map(([Id, Visibility]) => ({ Id, Visibility })),
})

const listing = (...extra) => ({
  Versions: [
    listed('4.2.4', '2026-08-27T17:54:05.179Z', [
      ['opt-new-vpc', 'Public'],
      ['opt-existing-vpc', 'Public'],
    ]),
    listed('5.10.5 (x86_64)', '2026-11-27T08:10:35.199Z'),
    listed('6.0.0 (x86_64)', '2026-11-27T18:08:50.847Z'),
    ...extra,
  ],
})

const titles = (result) => result.versions.map((entry) => entry.title)

test('restricts every version older than the pinned release once it is live', () => {
  const result = versionsToRestrict(listing(), '6.0.0')

  assert.equal(result.live, true)
  assert.deepEqual(titles(result), ['4.2.4', '5.10.5 (x86_64)'])
  assert.deepEqual(result.versions[0].deliveryOptionIds, ['opt-new-vpc', 'opt-existing-vpc'])
  assert.equal(PUBLIC_VERSIONS_KEPT, 1)
})

// A pinned release whose image fails its smoke test never reaches the listing.
// Waiting for it left 59 old versions public beside the release that had
// replaced them, so the newest public version is the anchor then.
test('restricts everything older than the newest public version while the pin is not live', () => {
  const result = versionsToRestrict(listing(), '6.4.0')

  assert.equal(result.live, false)
  assert.equal(result.anchor, '6.0.0 (x86_64)')
  assert.deepEqual(titles(result), ['4.2.4', '5.10.5 (x86_64)'])
})

test('restricts nothing on a listing without a public version', () => {
  const nothing = { live: false, anchor: null, versions: [], remaining: 0 }

  assert.deepEqual(versionsToRestrict({ Versions: [] }, '6.4.0'), nothing)
  assert.deepEqual(
    versionsToRestrict(
      { Versions: [listed('6.0.0 (x86_64)', '2026-11-27T18:08:50.847Z', [['opt-600', 'Restricted']])] },
      '6.0.0'
    ),
    nothing
  )
})

test('does not take a pinned release that is itself restricted for live', () => {
  const entity = listing(
    listed('6.4.0 (x86_64)', '2026-12-20T10:00:00.000Z', [['opt-640', 'Restricted']])
  )
  const result = versionsToRestrict(entity, '6.4.0')

  assert.equal(result.live, false)
  assert.equal(result.anchor, '6.0.0 (x86_64)')
  assert.deepEqual(titles(result), ['4.2.4', '5.10.5 (x86_64)'])
})

test('never restricts the only public version', () => {
  const entity = { Versions: [listed('6.0.0 (x86_64)', '2026-11-27T18:08:50.847Z')] }

  assert.deepEqual(versionsToRestrict(entity, '6.4.0'), {
    live: false,
    anchor: '6.0.0 (x86_64)',
    versions: [],
    remaining: 0,
  })
})

// AWS rejects a change that names more than 50 delivery options. The listing
// had 59 old versions with 60 options when the first restriction was due.
test('restricts in batches of whole versions that fit one change', () => {
  const day = (n) => new Date(Date.UTC(2026, 0, 1 + n)).toISOString()
  const entity = {
    Versions: [
      listed('1.0.0', day(0), [
        ['opt-a', 'Public'],
        ['opt-b', 'Public'],
      ]),
      ...Array.from({ length: 58 }, (_, n) => listed(`1.0.${n + 1} (x86_64)`, day(n + 1))),
      listed('2.0.0 (x86_64)', day(100)),
    ],
  }

  const first = versionsToRestrict(entity, '2.0.0')
  const ids = first.versions.flatMap((entry) => entry.deliveryOptionIds)
  assert.equal(RESTRICT_DELIVERY_OPTIONS_MAX, 50)
  assert.equal(ids.length, 50)
  assert.equal(first.versions.length, 49)
  assert.equal(first.remaining, 10)
  assert.equal(first.versions[0].title, '1.0.0')
  assert.doesNotThrow(() => buildRestrictChangeSet({ product: 'prod-example', deliveryOptionIds: ids }))

  // The next run sees those as restricted and takes the rest.
  const done = new Set(ids)
  for (const entry of entity.Versions) {
    for (const option of entry.DeliveryOptions) {
      if (done.has(option.Id)) option.Visibility = 'Restricted'
    }
  }
  const second = versionsToRestrict(entity, '2.0.0')
  assert.equal(second.versions.length, 10)
  assert.equal(second.remaining, 0)
  assert.equal(second.versions.at(-1).title, '1.0.58 (x86_64)')
})

test('does not split a version across two changes', () => {
  const entity = {
    Versions: [
      listed('1.0.0', '2026-01-01T00:00:00.000Z'),
      listed('1.0.1', '2026-01-02T00:00:00.000Z', [
        ['opt-a', 'Public'],
        ['opt-b', 'Public'],
      ]),
      listed('2.0.0 (x86_64)', '2026-02-01T00:00:00.000Z'),
    ],
  }

  const result = versionsToRestrict(entity, '2.0.0', 1, 2)
  assert.deepEqual(titles(result), ['1.0.0'])
  assert.equal(result.remaining, 1)
  assert.throws(() => versionsToRestrict(entity, '2.0.0', 1, 1), /1\.0\.1 has more delivery options/)
  assert.throws(() => versionsToRestrict(entity, '2.0.0', 1, 0), /at least one delivery option/)
})

test('refuses to build a change longer than AWS accepts', () => {
  const deliveryOptionIds = Array.from({ length: 51 }, (_, n) => `opt-${n}`)

  assert.throws(
    () => buildRestrictChangeSet({ product: 'prod-example', deliveryOptionIds }),
    /at most 50 delivery options, got 51/
  )
})

// A pin can point behind the listing, after a rollback. What is newer than the
// pin stays, so the newest version is never the one closed.
test('never restricts the pinned release or anything newer', () => {
  const entity = listing(listed('6.4.0 (x86_64)', '2026-12-20T10:00:00.000Z'))

  assert.deepEqual(titles(versionsToRestrict(entity, '6.0.0')), ['4.2.4', '5.10.5 (x86_64)'])
  assert.deepEqual(titles(versionsToRestrict(entity, '6.4.0')), [
    '4.2.4',
    '5.10.5 (x86_64)',
    '6.0.0 (x86_64)',
  ])
})

// AWS rejects the whole change set for an option that is not public, and the
// second run after a restriction must find nothing left to do.
test('names only delivery options that are still public', () => {
  const entity = {
    Versions: [
      listed('4.2.4', '2026-08-27T17:54:05.179Z', [
        ['opt-new-vpc', 'Restricted'],
        ['opt-existing-vpc', 'Public'],
      ]),
      listed('5.10.5 (x86_64)', '2026-11-27T08:10:35.199Z', [['opt-5105', 'Restricted']]),
      listed('5.10.6 (x86_64)', '2026-11-27T09:00:00.000Z', [['opt-5106', 'Limited']]),
      listed('6.0.0 (x86_64)', '2026-11-27T18:08:50.847Z'),
    ],
  }

  assert.deepEqual(versionsToRestrict(entity, '6.0.0').versions, [
    { title: '4.2.4', deliveryOptionIds: ['opt-existing-vpc'] },
  ])
})

// Age is the listing's CreationDate, not the order of the array or the number
// in the title.
test('decides age by creation date, and leaves a version without one alone', () => {
  const entity = {
    Versions: [
      listed('6.0.0 (x86_64)', '2026-11-27T18:08:50.847Z'),
      listed('9.9.9 (x86_64)', '2026-09-01T00:00:00.000Z'),
      listed('5.0.0 (x86_64)', undefined),
      listed('5.1.0 (x86_64)', 'not a date'),
      listed('4.2.4', '2026-08-27T17:54:05.179Z'),
    ],
  }

  assert.deepEqual(titles(versionsToRestrict(entity, '6.0.0')), ['4.2.4', '9.9.9 (x86_64)'])
})

test('does not confuse the pinned release with a neighbour when restricting', () => {
  const entity = {
    Versions: [listed('6.0.0 (x86_64)', '2026-11-27T18:08:50.847Z')],
  }

  assert.equal(versionsToRestrict(entity, '6.0').live, false)
  assert.equal(versionsToRestrict(entity, '6.0.00').live, false)
  assert.equal(versionsToRestrict(entity, '16.0.0').live, false)
})

test('keeps more recent versions public only when told to', () => {
  assert.deepEqual(titles(versionsToRestrict(listing(), '6.0.0', 2)), ['4.2.4'])
  assert.deepEqual(titles(versionsToRestrict(listing(), '6.0.0', 5)), [])
  assert.throws(
    () => versionsToRestrict(listing(), '6.0.0', 0),
    /at least one version stays public/
  )
})

test('refuses to decide on a document that is not the listing', () => {
  assert.throws(() => versionsToRestrict(listing(), ''), /missing: version/)
  assert.throws(() => versionsToRestrict({}, '6.0.0'), /no Versions array/)
  assert.throws(() => versionsToRestrict(null, '6.0.0'), /no Versions array/)
})

test('restricts a batch in one change', () => {
  const changeSet = buildRestrictChangeSet({
    product: 'prod-example',
    deliveryOptionIds: ['opt-a', 'opt-b', 'opt-a'],
  })

  assert.deepEqual(changeSet, [
    {
      ChangeType: 'RestrictDeliveryOptions',
      Entity: { Identifier: 'prod-example', Type: 'AmiProduct@1.0' },
      DetailsDocument: { DeliveryOptionIds: ['opt-a', 'opt-b'] },
    },
  ])
  assert.throws(
    () =>
      buildRestrictChangeSet({
        product: 'prod-example',
        deliveryOptionIds: [],
      }),
    /deliveryOptionIds/
  )
  assert.throws(
    () => buildRestrictChangeSet({ product: '', deliveryOptionIds: ['opt-a'] }),
    /missing: product/
  )
})

test('prints what to restrict from the entity document in a file', (t) => {
  const directory = mkdtempSync(join(tmpdir(), 'marketplace-restrict-'))
  t.after(() => rmSync(directory, { recursive: true, force: true }))
  const file = join(directory, 'entity.json')
  writeFileSync(file, JSON.stringify(listing()))

  const run = (version) =>
    JSON.parse(
      runCli(['restrict', '--product', 'prod-example', '--version', version, '--entity-file', file])
    )

  const live = run('6.0.0')
  assert.equal(live.live, true)
  assert.deepEqual(live.titles, ['4.2.4', '5.10.5 (x86_64)'])
  assert.deepEqual(live.changeSet[0].DetailsDocument.DeliveryOptionIds, [
    'opt-new-vpc',
    'opt-existing-vpc',
    'opt-5.10.5 (x86_64)',
  ])

  assert.equal(live.anchor, '6.0.0 (x86_64)')
  assert.equal(live.remaining, 0)

  // Not on the listing: the newest public version is the anchor instead.
  const notLive = run('6.4.0')
  assert.equal(notLive.live, false)
  assert.equal(notLive.anchor, '6.0.0 (x86_64)')
  assert.deepEqual(notLive.titles, ['4.2.4', '5.10.5 (x86_64)'])
  assert.throws(() => runCli(['restrict', '--version', '6.0.0']), /missing: entity-file/)
})
