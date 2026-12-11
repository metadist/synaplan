// Reads what maintainers decided on the pull requests of a release.
//
// A release aggregates every pull request merged since the previous one, and
// the mobile route is computed from that range. Two decisions live on the pull
// requests and have to reach the release:
//
// - An escalation label (`mobile-impact:store-required`, ...) on any merged
//   pull request applies to the whole release.
// - A path under `otaApprovalRequired` ships over the air only when every
//   pull request that changed it in the range carries the approval label.
//
// Everything here fails closed: a commit without a merged pull request, a
// commit with an unlabeled one, or an unreadable answer leaves the path
// unapproved, and an API error aborts the run instead of guessing.

import { execFileSync } from 'node:child_process'

const SHA = /^[0-9a-f]{40}$/i
const REPOSITORY = /^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/

const normalizedPullRequests = (value, commit) => {
  if (!Array.isArray(value)) {
    throw new Error(`Pull request lookup for ${commit} did not return a list.`)
  }

  return value.map((pullRequest) => ({
    number: pullRequest.number,
    merged: pullRequest.merged === true,
    labels: [...pullRequest.labels]
  }))
}

/**
 * @param {object} input
 * @param {string[]} input.commits every commit of the release range
 * @param {Map<string, string[]>} input.pathCommits approval-required path -> commits that changed it
 * @param {(commits: string[]) => Map<string, unknown>} input.readPullRequests
 *   pull requests associated with each commit, as `{ number, merged, labels: string[] }`
 * @param {object} input.policy the mobile impact policy
 */
export const resolveReleasePullRequests = ({ commits, pathCommits, readPullRequests, policy }) => {
  const approvalLabel = policy.labels.otaApproval
  const escalationLabels = new Set(
    policy.classifications.map((classification) => policy.labels[classification])
  )
  const wanted = [...new Set([...commits, ...[...pathCommits.values()].flat()])]
  const answer = wanted.length > 0 ? readPullRequests(wanted) : new Map()
  const mergedPullRequests = (commit) => {
    // A commit the reader did not answer for is an error, not "no pull request".
    if (!answer.has(commit)) {
      throw new Error(`Pull request lookup returned nothing for ${commit}.`)
    }
    return normalizedPullRequests(answer.get(commit), commit).filter((pullRequest) => pullRequest.merged)
  }

  const labels = new Set()
  for (const commit of commits) {
    for (const pullRequest of mergedPullRequests(commit)) {
      for (const label of pullRequest.labels) {
        if (escalationLabels.has(label)) labels.add(label)
      }
    }
  }

  const approvedPaths = []
  const unapproved = []
  for (const [path, changes] of pathCommits) {
    const blockers = []
    for (const commit of changes) {
      const pullRequests = mergedPullRequests(commit)
      if (pullRequests.length === 0) {
        blockers.push(`${commit.slice(0, 12)} has no merged pull request`)
        continue
      }
      for (const pullRequest of pullRequests) {
        if (!pullRequest.labels.includes(approvalLabel)) {
          blockers.push(`#${pullRequest.number} lacks ${approvalLabel}`)
        }
      }
    }
    // A path nobody changed in the range has nothing to approve it by.
    if (changes.length === 0) blockers.push('no commit in the range changed it')

    if (blockers.length === 0) approvedPaths.push(path)
    else unapproved.push({ path, blockers: [...new Set(blockers)].sort() })
  }

  return {
    labels: [...labels].sort(),
    approvedPaths: approvedPaths.sort(),
    unapproved: unapproved.sort((left, right) => (left.path < right.path ? -1 : 1))
  }
}

const BATCH_SIZE = 40
const PULL_REQUEST_LIMIT = 20
const LABEL_LIMIT = 100

const batchQuery = (commits) => `query($owner: String!, $name: String!) {
  repository(owner: $owner, name: $name) {
${commits.map((commit, index) => `    c${index}: object(oid: "${commit}") {
      ... on Commit {
        associatedPullRequests(first: ${PULL_REQUEST_LIMIT}) {
          pageInfo { hasNextPage }
          nodes { number merged labels(first: ${LABEL_LIMIT}) { pageInfo { hasNextPage } nodes { name } } }
        }
      }
    }`).join('\n')}
  }
}`

/**
 * Pull requests of many commits, read with the GitHub CLI (needs GH_TOKEN).
 * One GraphQL request answers a batch of commits; a request per commit takes
 * minutes on a release with a few hundred of them.
 */
export const githubPullRequestReader = (repository, run = execFileSync) => {
  if (!REPOSITORY.test(repository)) {
    throw new Error(`Cannot read pull requests of an unrecognized repository: ${repository}`)
  }
  const [owner, name] = repository.split('/')

  return (commits) => {
    const result = new Map()
    for (const commit of commits) {
      if (!SHA.test(commit)) {
        throw new Error(`Cannot read pull requests of an abbreviated or invalid commit: ${commit}`)
      }
    }

    for (let start = 0; start < commits.length; start += BATCH_SIZE) {
      const batch = commits.slice(start, start + BATCH_SIZE)
      const output = run(
        'gh',
        ['api', 'graphql', '-f', `query=${batchQuery(batch)}`, '-f', `owner=${owner}`, '-f', `name=${name}`],
        { encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 }
      )
      const objects = JSON.parse(output).data?.repository
      if (!objects) {
        throw new Error(`GitHub did not return repository ${repository}.`)
      }

      batch.forEach((commit, index) => {
        const connection = objects[`c${index}`]?.associatedPullRequests
        if (!connection) {
          throw new Error(`GitHub does not know commit ${commit} in ${repository}.`)
        }
        // A truncated list could hide the one unlabeled pull request.
        if (connection.pageInfo.hasNextPage || connection.nodes.some((node) => node.labels.pageInfo.hasNextPage)) {
          throw new Error(`Commit ${commit} has more pull requests or labels than one request returns.`)
        }
        result.set(commit, connection.nodes.map((node) => ({
          number: node.number,
          merged: node.merged,
          labels: node.labels.nodes.map((label) => label.name)
        })))
      })
    }

    return result
  }
}
