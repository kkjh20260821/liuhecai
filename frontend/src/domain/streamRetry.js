// Current published rewardWalletStream: 75–100% jitter on the capped base delay.
export function streamRetryDelay(base, random = Math.random) {
  return Math.round(base * (0.75 + random() * 0.25))
}
