export const rolePermissionGroups = [
  {
    "key": "admin",
    "name": "管理后台",
    "icon": "管",
    "description": "平台运营与配置页面",
    "items": [
      {
        "code": "ADMIN_OVERVIEW",
        "name": "数据总览",
        "description": "查看全局会员与充值指标"
      },
      {
        "code": "ADMIN_DATA_CENTER",
        "name": "数据中心",
        "description": "查看经营、代理与风险分析"
      },
      {
        "code": "ADMIN_MEMBERS",
        "name": "会员管理",
        "description": "会员管控、钱包、层级关系与返佣设置"
      },
      {
        "code": "ADMIN_INVITES",
        "name": "邀请代理",
        "description": "创建并维护所属一级代理"
      },
      {
        "code": "ADMIN_PLANS",
        "name": "套餐管理",
        "description": "查看及调整套餐配置"
      },
      {
        "code": "ADMIN_PAYMENTS",
        "name": "充值汇总",
        "description": "查看充值订单与统计"
      },
      {
        "code": "ADMIN_ISSUES",
        "name": "开奖管理",
        "description": "维护期号、开奖与结算"
      },
      {
        "code": "ADMIN_AUDIT",
        "name": "操作审计",
        "description": "查看管理员操作记录"
      }
    ]
  },
  {
    "key": "business",
    "name": "业务系统",
    "icon": "业",
    "description": "日常业务操作页面",
    "items": [
      {
        "code": "BUSINESS_DATA_CENTER",
        "name": "数据中心",
        "description": "查看号码、风险与经营数据"
      },
      {
        "code": "BUSINESS_SALESPERSONS",
        "name": "业务员与投注",
        "description": "业务员、玩法及录单页面"
      },
      {
        "code": "BUSINESS_ORDER_REVIEW",
        "name": "统计明细",
        "description": "查看订单和解析明细"
      },
      {
        "code": "BUSINESS_ISSUES",
        "name": "开奖管理",
        "description": "进入业务端开奖页面"
      },
      {
        "code": "BUSINESS_ACCOUNT",
        "name": "账号设置",
        "description": "订阅、设备和教程页面"
      },
      {
        "code": "BUSINESS_INVITES",
        "name": "邀请奖励",
        "description": "邀请、返利与奖励页面"
      },
      {
        "code": "BUSINESS_DOWNLOAD",
        "name": "下载中心",
        "description": "访问客户端下载页面"
      }
    ]
  }
]
