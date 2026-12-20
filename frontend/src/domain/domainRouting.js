import {api} from '../api'
import { safeDomainRedirect } from './domainRedirect'

export async function redirectFailedDomainLogin(error, { isCurrent = () => true } = {}) {
  if(!isCurrent()||![401,403,422,429].includes(error?.status))return false
  try {
    const result=await api.get('/api/domain-routing/login-failure-redirect',{signal:AbortSignal.timeout(5000)})
    const target=safeDomainRedirect(result?.redirectUrl)
    if(!target)return false
    if(!isCurrent())return false
    window.location.assign(target);return true
  } catch { return false }
}
