/** Shared error helper for the WeChat hook/decrypt channel modules. */
function safeError(code, message) { return Object.assign(new Error(message), { code }) }
module.exports = { safeError }
