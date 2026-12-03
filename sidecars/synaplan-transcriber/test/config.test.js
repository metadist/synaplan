import assert from 'node:assert/strict'
import test from 'node:test'
import { loadConfig } from '../src/config.js'

const JITSI = {
  SYNAPLAN_URL: 'http://synaplan.test',
  SYNAPLAN_TRANSCRIBER_SECRET: 'secret',
  TRANSCRIBER_MODE: 'jitsi',
  TRANSCRIBER_AUTH_TOKEN: 'token',
}

test('TRANSCRIBER_LANGUAGE takes auto or any Whisper language code', () => {
  for (const language of ['auto', 'de', 'yue', 'haw', 'JA']) {
    assert.equal(
      loadConfig({ ...JITSI, TRANSCRIBER_LANGUAGE: language }).language,
      language.toLowerCase()
    )
  }
  assert.equal(loadConfig(JITSI).language, 'auto')
})

test('TRANSCRIBER_LANGUAGE refuses what is not a language code', () => {
  for (const language of ['german', 'de-DE', 'd', '12']) {
    assert.throws(
      () => loadConfig({ ...JITSI, TRANSCRIBER_LANGUAGE: language }),
      /TRANSCRIBER_LANGUAGE must be auto or a language code/
    )
  }
})
