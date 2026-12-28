// Admin entry paths. Override at build time via frontend/.env:
//   VITE_ADMIN_PATH=/dfh-control-your-secret
//   VITE_LEDGER_PATH=/dfh-ledger-your-secret
// Values must start with "/" and contain only [A-Za-z0-9_-]. Rebuild + redeploy after changing.
// Defaults are injected by vite.config.js define(); only the effective value reaches the browser bundle.
export const ADMIN_PATH = __ADMIN_PATH__
export const LEDGER_PATH = __LEDGER_PATH__
