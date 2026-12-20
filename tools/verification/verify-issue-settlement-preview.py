"""Read the deployed settlement routes using an existing local admin session; never enqueue a job."""
import datetime
import hashlib
import json
import pathlib
import sys
import time
import urllib.request
import urllib.error

root=pathlib.Path(__file__).resolve().parents[2]
reports=root/'docs/verification'
baseline_file=reports/'issue-settlement-preview-baseline-20261128.json'
state_file=root/'backend/runtime/preview-final-20261125.json'

def snapshot():
    state=json.loads(state_file.read_text(encoding='utf-8-sig'))
    business={k:v for k,v in state.items() if k not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
    parts=[state,*state.get('accountBusiness',{}).values()]
    quick=sum(t.get('status') in {'PENDING','PROCESSING','PREVIEW'} for p in parts for t in p.get('quickTasks',{}).values())
    settlement=sum(t.get('status') in {'QUEUED','RUNNING'} for t in state.get('settlementOperations',{}).values())
    deletions=sum(t.get('status') in {'QUEUED','RUNNING'} for t in state.get('issueDeletionJobs',{}).values())
    documents=sum(t.get('status')=='RUNNING' for t in state.get('currentDocumentRuns',{}).values())
    return {'businessDigest':hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest(),'nonAuthKeys':len(business),'activeQuickTasks':quick,'activeSettlementTasks':settlement,'activeDeletionTasks':deletions,'activeDocumentTasks':documents,'counts':{k:len(state.get(k,[])) for k in ['orders','salespersons','feedback']}}

if '--capture-baseline' in sys.argv:
    baseline=snapshot()
    assert not any(baseline[key] for key in ['activeQuickTasks','activeSettlementTasks','activeDeletionTasks','activeDocumentTasks']), 'Wait for queued business work before deployment'
    baseline_file.write_text(json.dumps(baseline,indent=2)+'\n',encoding='utf-8')
    print(json.dumps(baseline));sys.exit(0)

baseline=json.loads(baseline_file.read_text(encoding='utf-8'))
assert snapshot()['businessDigest']==baseline['businessDigest']
state=json.loads(state_file.read_text(encoding='utf-8-sig'))
tokens=[token for token,row in state.get('adminSessions',{}).items() if row.get('expiresAt',0)>time.time()]

def get(path,token=None):
    headers={'Accept':'application/json'}
    if token:headers['Cookie']='dfh_admin='+token
    request=urllib.request.Request('http://127.0.0.1:8896'+path,headers=headers)
    try:
        with urllib.request.urlopen(request,timeout=15) as response:return response.status,json.load(response),response.headers.get('Cache-Control')
    except urllib.error.HTTPError as error:return error.code,json.load(error),None

assert get('/api/admin/lottery/operations?lotteryCode=MACAU')[0]==401
used=False
for token in tokens:
    status,policy,cache=get('/api/admin/lottery/settlement-policy?lotteryCode=MACAU',token)
    if status in {401,403}:continue
    assert status==200 and policy['code']=='0' and cache=='no-store'
    assert policy['data']['modelVersion']=='local-mark-six-reference-20261127-v1' and policy['data']['sourceSettlementProven'] is False
    status,operations,cache=get('/api/admin/lottery/operations?lotteryCode=MACAU',token)
    assert status==200 and operations['code']=='0' and isinstance(operations['data'],list) and cache=='no-store'
    used=True;break
assert used, 'No existing usable admin session; no login or business fixture was created'
after=snapshot();assert after['businessDigest']==baseline['businessDigest']
review_probe={}
if '--reviews' in sys.argv:
    review_path='/api/admin/lottery/issues/2026801/reviews?lotteryCode=MACAU&page=1'
    assert get(review_path)[0]==401
    review_status,review_body,review_cache=get(review_path,token)
    assert review_status==409 and review_body['code']=='REVIEW_STATE_CHANGED', 'Daily preview must not contain fixture review jobs'
    review_probe={'anonymousReviewsStatus':401,'authenticatedNoTaskReviewsStatus':review_status,'reviewErrorCode':review_body['code']}
    assert snapshot()['businessDigest']==baseline['businessDigest']
report={'observedAt':datetime.datetime.now(datetime.timezone.utc).isoformat(),'scope':'Local existing-session GET policy/list only; no new login, policy write, job submission, settle or undo','existingAdminSessionUsed':True,'anonymousOperationsStatus':401,'policyReadStatus':200,'operationsReadStatus':200,'policyConfigured':policy['data']['configured'],'operationCount':len(operations['data']),'modelVersion':policy['data']['modelVersion'],'businessDigestPreserved':True,**after}
report.update(review_probe)
if '--deletions' in sys.argv:
    assert get('/api/admin/lottery/deletions?lotteryCode=MACAU')[0]==401
    checks=[]
    for market in ['MACAU','HONGKONG']:
        status,body,cache=get('/api/admin/lottery/deletions?lotteryCode='+market,token)
        assert status==200 and body['data']==[] and cache=='no-store'
        issue_status,issue_body,_=get('/api/admin/lottery/current?lotteryCode='+market,token)
        assert issue_status==200
        issue=issue_body['data']['issueNumber']
        status,body,cache=get('/api/admin/lottery/deletions/summary?lotteryCode='+market+'&issueNumber='+issue,token)
        expected=sum(o.get('lotteryCode')==market and o.get('issueNumber')==issue for b in [state,*state.get('accountBusiness',{}).values()] for o in b.get('orders',[]))
        assert status==200 and body['data']['orderCount']==expected and cache=='no-store'
        checks.append({'lotteryCode':market,'jobCount':0,'summaryOrderCount':expected,'noStore':True})
    assert snapshot()['businessDigest']==baseline['businessDigest']
    report['deletionReads']=checks;report['anonymousDeletionListStatus']=401
if '--current-documents' in sys.argv:
    path='/api/admin/order-statistics/current-documents/latest?lotteryCode='
    assert get(path+'ALL')[0]==401
    reads=[]
    for market in ['ALL','MACAU','HONGKONG']:
        status,body,cache=get(path+market,token)
        assert status==200 and body['code']=='0' and body['data']['status']=='NOT_STARTED' and body['data']['id'] is None and cache=='no-store'
        reads.append({'lotteryCode':market,'status':'NOT_STARTED','noStore':True})
    assert snapshot()['businessDigest']==baseline['businessDigest']
    report['currentDocumentReads']=reads
    report['anonymousCurrentDocumentsStatus']=401
    report['scope']='Local existing-session GET policy/list/latest only; no login, analytics submission, wager, settlement or deletion'
report_path='current-document-preview-20261128.json' if '--current-documents' in sys.argv else 'issue-deletion-preview-20261128.json' if '--deletions' in sys.argv else 'settlement-review-preview-20261128.json' if review_probe else 'issue-settlement-preview-20261128.json'
(reports/report_path).write_text(json.dumps(report,indent=2)+'\n',encoding='utf-8')
print(json.dumps(report))
