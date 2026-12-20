"""Independent fixed-selection money oracle for the actual proxy/MySQL integration run."""
import copy
import datetime
from decimal import Decimal, ROUND_HALF_UP
import hashlib
import json
from pathlib import Path
import subprocess
import time
import uuid


def cases():
    # Each outcome is specified for regular01/02/03/04/05/10,special07,year马.
    rows = []
    def add(code, win, lose, variant='A'):
        rows.extend([{'code': code, 'selection': win, 'won': True, 'variant': variant},
                     {'code': code, 'selection': lose, 'won': False, 'variant': variant}])
    add('TE_MA', [7], [8]); add('PING_MA', [1], [7])
    add('PING_TE_WEI', [0], [6], 'B'); rows[-1]['variant'] = 'A'
    add('PING_TE_XIAO', ['马'], ['牛'], 'B'); rows[-1]['variant'] = 'A'
    add('SAN_ZHONG_SAN', [1, 2, 3], [1, 2, 7])
    add('SAN_ZHONG_ER', [1, 2, 6], [1, 6, 7])
    add('ER_ZHONG_ER', [1, 2], [1, 7]); add('TE_CHUAN', [1, 7], [1, 2])
    add('ER_ZHONG_TE', [1, 7], [7, 8])
    for n in range(4, 16): add(f'BU_ZHONG_{n}', list(range(20, 20+n)), [1]+list(range(20, 19+n)))
    for n in range(2, 6):
        add(f'XIAO_LIAN_{n}', ['马', '蛇', '龙', '兔', '虎'][:n], ['马', '牛', '蛇', '龙', '兔'][:n], 'B')
        add(f'WEI_LIAN_{n}', [0, 1, 2, 3, 4][:n], [0, 6, 1, 2, 3][:n], 'B')
    rows.extend([{'code':'SAN_ZHONG_ER','selection':[1,2,3],'won':True,'variant':'B'},
                 {'code':'ER_ZHONG_TE','selection':[1,2],'won':True,'variant':'B'},
                 {'code':'PING_TE_XIAO','selection':['蛇'],'won':True,'variant':'A'},
                 {'code':'PING_TE_WEI','selection':[1],'won':True,'variant':'A'}])
    for n in range(2,6):
        rows.extend([{'code':f'XIAO_LIAN_{n}','selection':['蛇','龙','兔','虎','鸡'][:n],'won':True,'variant':'A'},
                     {'code':f'WEI_LIAN_{n}','selection':[1,2,3,4,5][:n],'won':True,'variant':'A'}])
    assert len(rows)==70 and len({r['code'] for r in rows})==29
    for row in rows: row['amount']='1.23'
    return rows


def expected(row, mode):
    cents=lambda n:int(n.quantize(Decimal('1'),rounding=ROUND_HALF_UP))
    stake=123;odds=Decimal('3.4567' if row['variant']=='B' else '12.3456')
    shared=row['code'] in ['SAN_ZHONG_ER','ER_ZHONG_TE']
    rate=Decimal('1.125' if shared or row['variant']=='A' else '2.375')
    payout=cents(Decimal(stake)*odds)+(stake if row['won'] and mode=='NET' else 0) if row['won'] else 0
    rebate=cents(Decimal(stake)*rate/100);player=payout+rebate-stake;operator=-player
    allocated=cents(Decimal(operator)*Decimal('15.5')/100)
    return {'stake':stake,'payout':payout,'rebate':rebate,'playerNet':player,'operatorNet':operator,'allocatedShare':allocated,'retained':operator-allocated}


def money(n):
    return format(Decimal(n)/100,'.2f')


def run_matrix(call, request, check, restart_api, env, smoke_order, admin_password, root):
    executable=Path(r'C:\Program Files\MySQL\MySQL Server 8.0\bin\mysql.exe')
    def sql(statement):
        command=[str(executable),'--no-defaults','--host=127.0.0.1','--port='+env['DB_PORT'],'--user='+env['DB_USER'],
                 '--database='+env['DB_NAME'],'--default-character-set=utf8mb4','--batch','--raw','--skip-column-names','-e',statement]
        return subprocess.check_output(command,creationflags=subprocess.CREATE_NO_WINDOW,stderr=subprocess.PIPE,timeout=30).decode('utf-8').strip()
    check('matrix owns a previously blank dedicated database',sql('SELECT COUNT(*) FROM orders')=='1' and sql('SELECT COUNT(*) FROM local_settlement_operations')=='0')
    with request('/api/bets/tema/'+smoke_order['id']+'?requestId=matrix-remove-smoke',method='DELETE') as response:
        check('remove only owned proxy smoke order before matrix',response.status==200)
    call('/api/admin/auth/login',{'username':'nginx-settlement-admin@example.test','password':admin_password})
    _,_,template=call('/api/salespersons/manager-replenishment/current')
    config=copy.deepcopy(template['playConfigs'])
    for row in config:
        row['odds']='3.4567' if row['variantCode']=='B' else '12.3456'
        row['rebateRate']='1.125' if row['playCode'] in ['SAN_ZHONG_ER','ER_ZHONG_TE'] or row['variantCode']=='A' else '2.375'
    person_input={'name':'独立MySQL结算矩阵','accountType':'NORMAL','shareRate':'15.5','rebateEnabled':True,'playConfigs':config,'rules':[]}
    _,_,person=call('/api/salespersons',person_input)
    person_id=str(person['id'])
    def profile_time(value):
        seconds,micros=value.split('.')
        return (datetime.datetime.fromtimestamp(int(seconds),datetime.timezone.utc)+datetime.timedelta(microseconds=int(micros))).astimezone(datetime.timezone(datetime.timedelta(hours=8))).strftime('%Y-%m-%d %H:%M:%S.%f')
    check('new HTTP salesperson microsecond revision persists to SQL exactly',sql("SELECT DATE_FORMAT(s.updated_at,'%Y-%m-%d %H:%i:%s.%f') FROM salespersons s JOIN runtime_salesperson_links l ON l.salesperson_id=s.id WHERE l.public_id='"+person_id+"'")==profile_time(person['profile']['updatedAt']))
    wallet=sql('SELECT MD5(CAST(JSON_ARRAYAGG(JSON_OBJECT("id",id,"balance",available_balance,"frozen",frozen_balance)) AS CHAR)) FROM wallets')
    fixtures=cases();orders={};market_issues={};evidence=[]
    def listing(market):
        result=[];page=1
        while True:
            _,_,data=call(f'/api/bets/tema?lotteryCode={market}&salespersonId={person_id}&page={page}&pageSize=50')
            result+=data['items']
            if not data['hasMore']: return result,data['summary']
            page+=1
    def poll(market,task_id):
        deadline=time.monotonic()+60;seen=[]
        while time.monotonic()<deadline:
            _,_,task=call('/api/admin/lottery/operations/'+task_id+'?lotteryCode='+market,timeout=30)
            if not seen or seen[-1]!=task['status']:seen.append(task['status'])
            if task['status']=='COMPLETED':return task,seen
            assert task['status'] in ['QUEUED','RUNNING'],f'Matrix operation {task_id}: {task["status"]} {task.get("error")}'
            time.sleep(.15)
        raise AssertionError('Matrix worker operation timeout')
    def financial_digest():
        return sql('SELECT MD5(CAST(JSON_OBJECT("orders",JSON_EXTRACT(state_json,"$.orders"),"policy",JSON_EXTRACT(state_json,"$.settlementPolicies"),"operations",JSON_EXTRACT(state_json,"$.settlementOperations"),"issues",JSON_EXTRACT(state_json,"$.issueCatalog")) AS CHAR)) FROM app_state WHERE id=1')
    for market in ['MACAU','HONGKONG']:
        _,_,issue=call('/api/current-issue?lotteryCode='+market)
        check('matrix issue open and actual year mapping '+market,issue['status']=='OPEN' and issue['zodiacConfig']['yearZodiac']=='马')
        market_issues[market]=issue['current'];created=[]
        for index,fixture in enumerate(fixtures):
            direct=fixture['code'] in ['TE_MA','PING_MA','PING_TE_WEI','PING_TE_XIAO']
            payload={'requestId':'matrix-'+market+'-'+str(index)+'-'+uuid.uuid4().hex,'salespersonId':person_id,'lotteryCode':market,
                     'issueNumber':issue['current'],'playCode':fixture['code'],'zodiacRevision':issue['zodiacConfig']['revision']}
            if direct:payload['items']=[{'selection':fixture['selection'][0],'amount':fixture['amount']}]
            else:payload.update(mode='NORMAL',selected=fixture['selection'],heads=[],tails=[],unitAmount=fixture['amount'])
            endpoint='/api/bets/manual' if direct else '/api/bets/manual/combination'
            status,_,saved=call(endpoint,payload,timeout=30)
            assert status==201 and saved['order']['totalAmount']=='1.23' and len(saved['order']['items'])==1,fixture
            created.append({'id':saved['order']['id'],'requestId':payload['requestId'],'originalItems':saved['order']['items'],'fixture':fixture})
        orders[market]=created
        rows,total=listing(market)
        check('all29 plays70 real proxy orders persisted '+market,len(rows)==70 and total['amount']=='86.10' and {r['id'] for r in rows}=={r['id'] for r in created},orders=70,amount='86.10')
        check('SQL original headers/items match matrix '+market,sql("SELECT COUNT(*) FROM orders o JOIN issues i ON i.id=o.issue_id WHERE i.lottery_code='"+market+"' AND o.status='RECORDED'")=='70')
    # Change current profile after both markets are recorded;all expectations stay with the saved original snapshot.
    _,_,profile=call('/api/salespersons/'+person_id)
    altered=copy.deepcopy(config)
    for row in altered:row['odds']='99';row['rebateRate']='0'
    changed={**person_input,'playConfigs':altered,'shareRate':'0','expectedUpdatedAt':profile['profile']['updatedAt']}
    call('/api/salespersons/'+person_id,changed,method='PUT')
    changed_profile=call('/api/salespersons/'+person_id)[2]
    check('edited HTTP salesperson microsecond revision persists to SQL exactly',sql("SELECT DATE_FORMAT(s.updated_at,'%Y-%m-%d %H:%i:%s.%f') FROM salespersons s JOIN runtime_salesperson_links l ON l.salesperson_id=s.id WHERE l.public_id='"+person_id+"'")==profile_time(changed_profile['profile']['updatedAt']))
    check('current profile really changed while original snapshots remain',call('/api/bets/play-context?playCode=TE_MA&salespersonId='+person_id)[2]['oddsA']==99)
    for market in ['MACAU','HONGKONG']:
        issue=market_issues[market]
        _,_,catalog=call('/api/admin/lottery/issues?lotteryCode='+market)
        target=next(row for row in catalog['items'] if row['issueNumber']==issue)
        draw_time=datetime.datetime.fromisoformat(target['drawAt'].replace('Z','+00:00'))
        if draw_time.tzinfo is None:draw_time=draw_time.replace(tzinfo=datetime.timezone(datetime.timedelta(hours=8)))
        call('/api/admin/lottery/issues/'+issue+'?lotteryCode='+market,{'expectedRevision':target['revision'],'requestId':'matrix-draw-'+market,
             'openAt':(draw_time-datetime.timedelta(hours=12)).isoformat(),'drawAt':draw_time.isoformat(),'numbers':[1,2,3,4,5,10,7]},method='PUT')
        for mode in ['GROSS','NET']:
            _,_,policy=call('/api/admin/lottery/settlement-policy?lotteryCode='+market)
            call('/api/admin/lottery/settlement-policy?lotteryCode='+market,{'expectedRevision':policy['revision'],'modelVersion':policy['modelVersion'],'oddsMode':mode},method='PUT')
            endpoint='/api/admin/lottery/issues/'+issue+'/settle-task?lotteryCode='+market;key='matrix-settle-'+market+'-'+mode
            _,_,queued=call(endpoint,{},headers={'Idempotency-Key':key},timeout=30);task,statuses=poll(market,queued['id'])
            check('all70 orders settled atomically '+market+' '+mode,task['total']==task['completed']==70 and task['sourceSettlementProven'] is False,statuses=statuses)
            totals={field:0 for field in expected(fixtures[0],mode)};byid={r['id']:r for r in listing(market)[0]};case_results=[]
            for record in orders[market]:
                f=record['fixture'];want=expected(f,mode);saved=byid[record['id']]
                _,_,items=call('/api/bets/tema/'+record['id']+'/items',timeout=30);item=items[0]
                assert len(items)==1 and saved['status']=='SETTLED' and item['id']==record['originalItems'][0]['id']
                assert item['resultStatus']==('WON' if f['won'] else 'LOST') and item['settlementVariantCode']==f['variant'],f
                for field,value in want.items():
                    assert saved['settlementRead']['money'][field]==money(value),(market,mode,f,field,saved['settlementRead']['money'],want)
                    totals[field]+=value
                assert item['winAmount']==money(want['payout']) and item['rebateAmount']==money(want['rebate']) and item['settlementAmount']==money(want['playerNet'])
                case_results.append({'playCode':f['code'],'selection':f['selection'],'won':f['won'],'variant':f['variant'],'money':{k:money(v) for k,v in want.items()}})
            check('independent Decimal oracle matches all item/order receipts '+market+' '+mode,len(case_results)==70,verifiedItems=70)
            rows,summary=listing(market);want_summary={'amount':money(totals['stake']),'rebate':money(totals['rebate']),'win':money(totals['payout']),'settlement':money(totals['playerNet'])}
            check('complete account list summary matches independent oracle '+market+' '+mode,summary==want_summary,expected=want_summary)
            before=financial_digest()
            _,_,sidebar=call('/api/bets/settlements?lotteryCode='+market+'&issueNumber='+issue)
            check('sidebar saved net matches all29 '+market+' '+mode,any(str(r['salespersonId'])==person_id and r['settlement']==money(totals['playerNet']) for r in sidebar))
            _,_,center=call('/api/data-center/snapshot?lotteryCode='+market)
            check('data center saved aggregate matches all29 '+market+' '+mode,center['settlement']['money']=={k:money(v) for k,v in totals.items()})
            _,_,export=call('/api/bets/tema/image-export?lotteryCode='+market+'&salespersonId='+person_id+'&variant=detail',timeout=30)
            check('export includes every settled reference order '+market+' '+mode,len(export['rows'])==70 and all(r['settlementRead']['status']=='SETTLED' for r in export['rows']))
            check('all financial GETs preserve authoritative state '+market+' '+mode,financial_digest()==before)
            sql_totals=sql("SELECT CONCAT(SUM(stake_amount),'|',SUM(payout_amount),'|',SUM(rebate_amount),'|',SUM(player_net),'|',SUM(operator_net),'|',SUM(allocated_share),'|',SUM(retained_amount)) FROM local_settlement_order_results WHERE operation_id='"+task['id']+"'")
            check('SQL result decimals match every account total '+market+' '+mode,sql_totals=='|'.join(money(totals[k]) for k in totals),actual=sql_totals)
            normalized=sql("SELECT CONCAT(COUNT(*),'|',SUM(o.total_amount),'|',SUM(o.payout_amount),'|',SUM(o.rebate_amount),'|',SUM(o.settlement_amount)) FROM orders o JOIN issues i ON i.id=o.issue_id WHERE i.lottery_code='"+market+"' AND o.status='SETTLED'")
            check('normalized SQL headers commit the same money '+market+' '+mode,normalized=='70|'+ '|'.join(want_summary[k] for k in ['amount','win','rebate','settlement']),actual=normalized)
            replay=call(endpoint,{},headers={'Idempotency-Key':key})[2]
            check('settlement request replay keeps original completed task '+market+' '+mode,replay['id']==task['id'] and replay['status']=='COMPLETED')
            restart_api();resumed,resumed_summary=listing(market)
            check('full webman restart retains every result '+market+' '+mode,resumed_summary==want_summary and {r['id']:r['settlementRead'] for r in resumed}=={i:r['settlementRead'] for i,r in byid.items()})
            _,_,undo=call('/api/admin/lottery/issues/'+issue+'/undo-task?lotteryCode='+market,{},headers={'Idempotency-Key':'matrix-undo-'+market+'-'+mode},timeout=30);poll(market,undo['id'])
            restart_api();restored,restored_summary=listing(market);restored_byid={r['id']:r for r in restored}
            check('undo+restart restores original items and unknown final money '+market+' '+mode,len(restored)==70 and restored_summary['win'] is None and restored_summary['settlement'] is None and all(restored_byid[r['id']]['items']==r['originalItems'] and restored_byid[r['id']]['status']=='RECORDED' for r in orders[market]))
            check('SQL undo restores all headers and retains audit '+market+' '+mode,sql("SELECT COUNT(*) FROM orders o JOIN issues i ON i.id=o.issue_id WHERE i.lottery_code='"+market+"' AND o.status='RECORDED' AND o.payout_amount IS NULL AND o.settlement_amount IS NULL")== '70' and sql("SELECT COUNT(*) FROM local_settlement_order_results WHERE operation_id='"+task['id']+"'")=='70')
            old=call(endpoint,{},headers={'Idempotency-Key':key})[2]
            check('late original settlement submit stays UNDONE '+market+' '+mode,old['id']==task['id'] and old['status']=='UNDONE')
            evidence.append({'market':market,'issue':issue,'mode':mode,'orders':70,'money':{k:money(v) for k,v in totals.items()},'cases':case_results,'settlementId':task['id'],'undoId':undo['id'],'restartPreserved':True})
    check('all settlement cycles leave subscription wallets unchanged',sql('SELECT MD5(CAST(JSON_ARRAYAGG(JSON_OBJECT("id",id,"balance",available_balance,"frozen",frozen_balance)) AS CHAR)) FROM wallets')==wallet)
    check('both markets settled and undone in both odds modes',len(evidence)==4 and sql('SELECT COUNT(*) FROM local_settlement_order_results')=='280')
    call('/api/admin/auth/logout',{})
    return {'scope':'Local reference model only;not sourcefinancial equivalence','markets':2,'plays':29,'originalOrders':140,'itemEvaluations':280,'cycles':evidence,'walletUnchanged':True,'currentProfileChangedBeforeSettlement':True,'workerNotDirectCalculator':True,'oracle':'Independent explicit selections/outcomes plus Decimal ROUND_HALF_UP'}
