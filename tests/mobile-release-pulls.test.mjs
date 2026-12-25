import assert from 'node:assert/strict'
import test from 'node:test'

import { loadPolicy } from '../scripts/mobile-impact.mjs'
import { githubPullRequestReader, resolveReleasePullRequests } from '../scripts/mobile-release-pulls.mjs'

const policy = loadPolicy()
const APPROVED = policy.labels.otaApproval
const sha = (character) => character.repeat(40)
const pull = (number, labels = [], merged = true) => ({ number, merged, labels })
// Answers for every commit it is asked about, like the GitHub reader does.
const reader = (byCommit) => (commits) =>
  new Map(commits.map((commit) => [commit, byCommit[commit] ?? []]))
const resolve = (input) => resolveReleasePullRequests({ policy, commits: [], pathCommits: new Map(), ...input })

const PAYWALL = 'frontend/src/components/subscription/SubscriptionPaywallModal.vue'

test('approves a path when every pull request that changed it carries the label', () => {
  const result = resolve({
    commits: [sha('a'), sha('b')],
    pathCommits: new Map([[PAYWALL, [sha('a'), sha('b')]]]),
    readPullRequests: reader({
      [sha('a')]: [pull(1, [APPROVED])],
      [sha('b')]: [pull(2, [APPROVED, 'frontend'])]
    })
  })

  assert.deepEqual(result.approvedPaths, [PAYWALL])
  assert.deepEqual(result.unapproved, [])
})

test('one unlabeled pull request keeps the path unapproved', () => {
  const result = resolve({
    commits: [sha('a'), sha('b')],
    pathCommits: new Map([[PAYWALL, [sha('a'), sha('b')]]]),
    readPullRequests: reader({
      [sha('a')]: [pull(1, [APPROVED])],
      [sha('b')]: [pull(2)]
    })
  })

  assert.deepEqual(result.approvedPaths, [])
  assert.deepEqual(result.unapproved, [{ path: PAYWALL, blockers: [`#2 lacks ${APPROVED}`] }])
})

test('a commit without a merged pull request keeps the path unapproved', () => {
  const direct = resolve({
    commits: [sha('a')],
    pathCommits: new Map([[PAYWALL, [sha('a')]]]),
    readPullRequests: reader({})
  })
  assert.deepEqual(direct.approvedPaths, [])
  assert.match(direct.unapproved[0].blockers[0], /has no merged pull request/)

  // A labeled pull request that was closed without merging approves nothing.
  const closed = resolve({
    commits: [sha('a')],
    pathCommits: new Map([[PAYWALL, [sha('a')]]]),
    readPullRequests: reader({ [sha('a')]: [pull(3, [APPROVED], false)] })
  })
  assert.deepEqual(closed.approvedPaths, [])
})

test('a path without a commit in the range is not approved', () => {
  const result = resolve({
    pathCommits: new Map([[PAYWALL, []]]),
    readPullRequests: reader({})
  })

  assert.deepEqual(result.approvedPaths, [])
  assert.deepEqual(result.unapproved[0].blockers, ['no commit in the range changed it'])
})

test('collects escalation labels of every merged pull request and nothing else', () => {
  const result = resolve({
    commits: [sha('a'), sha('b'), sha('c')],
    readPullRequests: reader({
      [sha('a')]: [pull(1, ['mobile-impact:store-required', APPROVED, 'bug'])],
      [sha('b')]: [pull(2, ['mobile-impact:backend-only'])],
      [sha('c')]: [pull(3, ['mobile-impact:ota-candidate'], false)]
    })
  })

  // The approval label is not an escalation label: it reaches the classifier
  // only as approved paths, never as a release-wide switch.
  assert.deepEqual(result.labels, ['mobile-impact:backend-only', 'mobile-impact:store-required'])
})

test('reads all commits in one call and rejects an incomplete answer', () => {
  const calls = []
  resolve({
    commits: [sha('a'), sha('b')],
    pathCommits: new Map([[PAYWALL, [sha('a')]]]),
    readPullRequests: (commits) => {
      calls.push(commits)
      return reader({ [sha('a')]: [pull(1, [APPROVED])] })(commits)
    }
  })
  assert.deepEqual(calls, [[sha('a'), sha('b')]])

  assert.throws(
    () => resolve({ commits: [sha('a')], readPullRequests: () => new Map() }),
    /returned nothing for a{40}/
  )
  assert.throws(
    () => resolve({ commits: [sha('a')], readPullRequests: () => new Map([[sha('a'), { message: 'Not Found' }]]) }),
    /did not return a list/
  )
})

const graphqlAnswer = (commits, node) => JSON.stringify({
  data: {
    repository: Object.fromEntries(commits.map((_, index) => [`c${index}`, node(index)]))
  }
})
const connection = (nodes, hasNextPage = false) => ({
  associatedPullRequests: {
    pageInfo: { hasNextPage },
    nodes: nodes.map(({ number, merged, labels, moreLabels = false }) => ({
      number,
      merged,
      labels: { pageInfo: { hasNextPage: moreLabels }, nodes: labels.map((name) => ({ name })) }
    }))
  }
})

test('the GitHub reader batches commits into GraphQL requests', () => {
  const commits = Array.from({ length: 45 }, (_, index) => index.toString(16).padStart(40, '0'))
  const batches = []
  const read = githubPullRequestReader('metadist/synaplan', (command, args) => {
    assert.equal(command, 'gh')
    assert.deepEqual(args.slice(0, 3), ['api', 'graphql', '-f'])
    assert.deepEqual(args.slice(4), ['-f', 'owner=metadist', '-f', 'name=synaplan'])
    const asked = [...args[3].matchAll(/oid: "([0-9a-f]{40})"/g)].map((match) => match[1])
    batches.push(asked)
    return graphqlAnswer(asked, (index) => connection([pull(Number.parseInt(asked[index], 16), [APPROVED])]))
  })

  const answer = read(commits)
  assert.deepEqual(batches.map((batch) => batch.length), [40, 5])
  assert.deepEqual(batches.flat(), commits)
  assert.deepEqual(answer.get(commits[44]), [{ number: 44, merged: true, labels: [APPROVED] }])
  assert.equal(answer.size, 45)
})

test('the GitHub reader fails closed on bad input and truncated answers', () => {
  const answering = (node) =>
    githubPullRequestReader('metadist/synaplan', (_command, args) =>
      graphqlAnswer([...args[3].matchAll(/oid: "/g)], node))

  assert.throws(() => githubPullRequestReader('not a repository'), /unrecognized repository/)
  assert.throws(() => answering(() => connection([]))(['abc123']), /abbreviated or invalid commit/)
  assert.throws(() => answering(() => null)([sha('a')]), /does not know commit/)
  assert.throws(() => answering(() => connection([], true))([sha('a')]), /more pull requests or labels/)
  assert.throws(
    () => answering(() => connection([{ ...pull(1), moreLabels: true }]))([sha('a')]),
    /more pull requests or labels/
  )
  assert.throws(
    () => githubPullRequestReader('metadist/synaplan', () => JSON.stringify({ data: { repository: null } }))([sha('a')]),
    /did not return repository/
  )
})
