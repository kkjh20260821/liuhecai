import test from 'node:test'
import assert from 'node:assert/strict'
import { safeDomainRedirect } from '../src/domain/domainRedirect.js'

test('failed-domain redirects accept only absolute HTTPS URLs without embedded credentials', () => {
  assert.equal(safeDomainRedirect('https://agent.example.test/sign-in'), 'https://agent.example.test/sign-in')
  for (const value of ['http://agent.example.test/', '//agent.example.test/', '/relative', 'https://user:secret@agent.example.test/', 'javascript:alert(1)', '', null, {}, 'https://']) assert.equal(safeDomainRedirect(value), null)
})
