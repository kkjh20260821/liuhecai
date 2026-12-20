<script setup>
import { useRoute } from 'vue-router'
import HelpIcon from '../components/HelpIcon.vue'
const route = useRoute()
const target = path => ({ path, query: route.query.mobile === '1' ? { mobile: '1' } : {} })
const steps = [
  { number:'01', category:'团队配置', title:'添加业务员', description:'建立业务员账号，并配置对应的赔率、返水、占成和可用玩法。', icon:'screen', path:'/sales', link:'进入业务员' },
  { number:'02', category:'日常录单', title:'录入业务订单', description:'选择澳门或香港当前期，手动输入或直接粘贴下注内容进行解析。', icon:'wallet', path:'/sales', link:'进入业务员' },
  { number:'03', category:'复核结算', title:'核对统计明细', description:'按彩种核对当期订单与解析结果，开奖后查看系统自动结算数据。', icon:'chart', path:'/bet-details', link:'进入统计明细' },
  { number:'04', category:'账户协作', title:'管理下级钱包', description:'从设置菜单给直属下级充值，资金流水和账户余额清晰可查。', icon:'gift', path:'/rewards', link:'进入邀请奖励' }
]
</script>
<template>
  <div class="help-center">
    <header class="help-heading"><span><HelpIcon name="book" /></span><div><small>ACCOUNT CENTER</small><h1>教程中心</h1><p>按业务流程快速熟悉系统的核心功能</p></div></header>
    <section class="help-tutorial">
      <div class="help-intro"><span>4 个步骤</span><h2>从建立团队到完成结算</h2><p>按照业务流程依次操作，几分钟即可熟悉系统。每个步骤都对应顶部导航中的一个核心功能。</p></div>
      <div class="help-steps">
        <article v-for="step in steps" :key="step.number">
          <span class="help-step-number" aria-hidden="true">{{ step.number }}</span><i><HelpIcon :name="step.icon" /></i>
          <div><small>{{ step.category }}</small><h3>{{ step.title }}</h3><p>{{ step.description }}</p><RouterLink :to="target(step.path)">{{ step.link }}<HelpIcon name="arrow" /></RouterLink></div>
        </article>
      </div>
      <section class="help-tip"><HelpIcon name="check"/><div><h3>建议先从测试订单开始</h3><p>第一次使用时可以创建一个业务员并录入少量测试数据，确认赔率、返水和录单结果符合预期后再正式使用。</p></div></section>
    </section>
  </div>
</template>
<style scoped>
.help-center{box-sizing:border-box;color:#202938;font-family:Inter,-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;font-size:12px;line-height:normal;width:100%;min-height:calc(100vh - 56px);padding:34px clamp(18px,4vw,54px) 60px;background:radial-gradient(circle at 90% -20%,#eaf2ff 0,transparent 30%),#f5f7fb}
.help-center>*{max-width:1160px;margin-left:auto;margin-right:auto}
.help-heading{display:flex;gap:14px;align-items:center;margin-bottom:26px}.help-heading>span{width:48px;height:48px;flex:none;background:#fff;box-shadow:0 7px 20px #23406812;border:1px solid #e2e8f0;border-radius:14px;display:grid;place-items:center;color:#2563eb}.help-heading svg{width:22px;height:22px}.help-heading>div{min-width:0}.help-heading small{font-size:9px;letter-spacing:1.7px;font-weight:850;color:#54739f}.help-heading h1{font-size:25px;letter-spacing:-.5px;color:#172133;margin:1px 0}.help-heading p{font-size:13px;color:#718096;margin:3px 0 0}
.help-tutorial{display:grid;grid-template-columns:290px minmax(0,1fr);gap:18px;background:#fff;border-radius:14px;box-shadow:0 10px 30px #193d6210}.help-intro{align-self:start;border-radius:16px;background:#18263a;color:#fff;padding:28px;position:sticky;top:24px}.help-intro>span{display:inline-block;padding:5px 9px;font-size:9px;font-weight:750;border:1px solid #ffffff1a;border-radius:99px;background:#ffffff14;color:#bed5fa}.help-intro h2{font-size:24px;line-height:1.3;margin:18px 0 9px;letter-spacing:-.5px}.help-intro p{font-size:12px;line-height:1.8;color:#b3c0d1;margin:0}.help-steps{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.help-steps article{position:relative;display:flex;gap:15px;padding:23px;border:1px solid #e2e8f0;border-radius:15px;min-height:190px;background:#fff;overflow:hidden}.help-step-number{position:absolute;top:7px;right:14px;letter-spacing:-2px;font-size:40px;font-weight:850;color:#eff2f6}.help-steps article>i{position:relative;z-index:1;display:grid;place-items:center;background:#edf4ff;border-radius:11px;flex:none;width:40px;height:40px;color:#346fca;font-style:normal}.help-steps article>i svg{width:19px;height:12px}.help-steps article>div{position:relative;z-index:1;min-width:0}.help-steps small{font-size:9px;letter-spacing:.8px;font-weight:800;color:#3473d0}.help-steps h3{font-size:15px;color:#263448;margin:3px 0 7px}.help-steps p{color:#718095;line-height:1.6;font-size:11px;margin:0;min-height:49px}.help-steps a{display:inline-flex;align-items:center;gap:2px;font-size:11px;font-weight:700;color:#2868c7;text-decoration:none;margin-top:13px}.help-steps a svg{width:12px;height:12px}.help-steps a:hover{text-decoration:underline}.help-tip{grid-column:2;display:flex;align-items:flex-start;gap:12px;background:#f1f9f5;border:1px solid #dbeade;border-radius:13px;padding:17px 19px;color:#386554}.help-tip>svg{flex:0 0 18px;width:18px;height:18px;margin-top:2px}.help-tip h3{font-size:12px;margin:0 0 3px}.help-tip p{font-size:10px;margin:0;line-height:1.6;color:#668577}
@media(max-width:900px){.help-tutorial{grid-template-columns:1fr}.help-tip{grid-column:auto}.help-intro{position:static}}
@media(max-width:680px){.help-center{padding:20px 12px 40px}.help-heading{align-items:flex-start}.help-heading h1{font-size:21px}.help-heading p{font-size:11px}.help-heading>span{width:42px;height:42px}.help-steps{grid-template-columns:1fr}.help-steps article{min-height:175px}}
</style>
