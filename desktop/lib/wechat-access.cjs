function wechatAccount(response) {
  const account = response?.data?.account || response?.data
  if ((response?.code !== 0 && response?.code !== '0') || !account || account.id == null) throw new Error('请先登录本机项目账号')
  if (account.trialExpired || !account.permissions?.includes('WECHAT_AUTOMATION')) throw new Error('当前账号没有微信采集权限或订阅已到期')
  if (account.roles?.includes('ADMIN') && !account.roles.includes('SUPER_ADMIN') && !account.permissions.includes('BUSINESS_SALESPERSONS')) throw new Error('当前账号没有业务员模块权限')
  return String(account.id)
}
module.exports = { wechatAccount }
