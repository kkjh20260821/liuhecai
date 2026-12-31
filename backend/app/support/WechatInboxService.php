<?php
namespace app\support;

final class WechatInboxService
{
    private const PAGE_SIZE = 20;

    public function __construct(private AccountStore $store, private string $owner) {}

    public function ingest(array $input, string $source = ''): array
    {
        $message = self::normalize($input);
        $generation=$input['watchGeneration']??null;
        $watchOwner=$input['watchOwner']??null;
        $id = ParserRuleConfig::digest([$this->owner, $message['wx_account'], $message['group_id'], $message['msg_id']]);
        // Display names may change between deliveries. The source payload may not.
        $digest = ParserRuleConfig::digest(array_diff_key($message, ['group_name'=>true, 'sender_name'=>true]));
        $bodyPath=WechatInboxBodyStore::pathFor($this->store->rootStore());
        $asyncAuto=getenv('WECHAT_ASYNC_AUTO_SUBMIT_ENABLED')==='true';
        $result = null;
        $this->store->update(function (array $state) use ($source, $message, $id, $digest, $generation, $watchOwner, $asyncAuto, $bodyPath, &$result) {
            self::authorize($state);
            $row = $state['wechatInbox'][$id] ?? null;
            $duplicate = $row !== null;
            if ($duplicate && !hash_equals($row['payloadDigest'], $digest)) {
                throw new QuickParseException('相同微信消息 ID 已存在，但消息内容不同', 'WECHAT_MESSAGE_CONFLICT', 409);
            }
            if($duplicate){
                WechatInboxBodyStore::put($this->owner,$id,$digest,$message['content'],$bodyPath,$message['raw_xml']);
                unset($row['content'],$row['raw_xml']);
            }
            $groupKey = ParserRuleConfig::digest([$message['wx_account'],$message['group_id']]);
            if (!$duplicate) {
                if ($source !== '') {
                    [$binding,$reason]=WechatWatch::binding($state,$message);
                    if (!$binding || ($watchOwner!==null && $watchOwner!==$binding['salespersonId']) || $message['sender_id']===$message['group_id'] || self::screenGroup($message['group_id'])) {
                        throw new QuickParseException('监听群已暂停、重名或归属变化','GROUP_INACTIVE',409);
                    }
                    if ($generation===null) throw new QuickParseException('旧队列无群配置版本，请人工核对','WATCH_HISTORY',422);
                    if ($message['msg_time']<$binding['startedAt']) throw new QuickParseException('早于首次监听时间','WATCH_HISTORY',422);
                    $message['bindingMode']='GROUP_NAME';
                    $state['wechatGroups'][$groupKey]['source']=$source;
                    $state['wechatGroups'][$groupKey]['lastReceipt']=$id;
                } else {
                    [$binding, $reason] = self::resolveBinding($state, $message);
                }
                $now = date(DATE_ATOM);
                $row = $message + ['source'=>$source ?: 'manual','id'=>$id, 'payloadDigest'=>$digest, 'status'=>$reason === null ? 'PENDING' : 'IGNORED',
                    'taskId'=>null, 'attempt'=>0, 'orderIds'=>[], 'salespersonId'=>$binding['salespersonId']??null,
                    'errorMessage'=>$reason, 'errorCode'=>null, 'createdAt'=>$now, 'updatedAt'=>$now];
                if (WechatRecallService::isRecall($row)) {
                    // A withdrawal never parses as a bet: it only names its target.
                    $row['status'] = 'PENDING';
                    $row['errorCode'] = null;
                    $row['errorMessage'] = '撤回事件等待撤销原单';
                } elseif ($source !== '' && $reason === null && ($binding['autoSubmit']??false) === true && $generation===$binding['generation']
                    && $message['msg_time'] >= $binding['autoSince']) {
                    if ($asyncAuto) {
                        $row['automatic'] = true;
                        $row['automaticQueued'] = true;
                        $row['bindingRevision'] = $binding['revision'];
                        $row['bindingGeneration'] = $binding['generation']??null;
                        $row['status'] = 'QUEUED';
                    } else {
                        try {
                            MembershipEntitlements::assertSnapshotFeature($state, 'AUTO_PROCESS');
                            if (($paused = RecordingStatus::rejection()) !== null) {
                                throw new QuickParseException($paused['message'], 'ORDER_RECORDING_PAUSED', 409);
                            }
                            $row['automatic'] = true;
                            [$task] = self::prepareReview($state, $row, ['lotteryCode'=>$binding['lotteryCode']??null]);
                            $queued = (new QuickTaskService($this->store))->enqueueInSnapshot($state, $this->owner, $task, $id);
                            $row['taskId'] = $queued['taskId'];
                            $row['attempt'] = 1;
                            $row['bindingRevision'] = $binding['revision'];
                            $row['bindingGeneration'] = $binding['generation']??null;
                            $row['status'] = 'QUEUED';
                        } catch (AccountException|QuickParseException|\InvalidArgumentException $e) {
                            // No receipt is committed on backpressure. The durable client retries the same ID.
                            if ($e instanceof QuickParseException && $e->errorCode==='QUICK_QUEUE_FULL') throw $e;
                            $needsPlay=$e instanceof QuickParseException && in_array($e->errorCode,['PLAY_REQUIRED','PLAY_SUBTYPE_REQUIRED'],true);
                            $row['status'] = $needsPlay?'PENDING':'FAILED';
                            $row['errorCode'] = $e instanceof QuickParseException ? $e->errorCode : ($e instanceof AccountException ? $e->errorCode : 'VALIDATION');
                            $row['errorMessage'] = $e->getMessage();
                        }
                    }
                }
                WechatInboxBodyStore::put($this->owner,$id,$digest,$message['content'],$bodyPath,$message['raw_xml']);
                unset($row['content'],$row['raw_xml']);
                $state['wechatInbox'][$id] = $row;
                if (WechatRecallService::isRecall($row)) {
                    $this->autoRecall($state, $id, $binding ?? null, $generation);
                    // The recall service owns the row's status once it runs; the
                    // local copy would otherwise return the pre-decision value.
                    $row = $state['wechatInbox'][$id];
                }
            } else {
                $row['duplicates'] = ($row['duplicates']??0)+1;
                $state['wechatInbox'][$id] = $row;
                // Some message sources provide the group name only on a later poll.
                // Fill missing display metadata once, then retry name resolution for
                // unresolved receipts. Never reopen an operator-ignored receipt or
                // alter a message that has already entered the recording workflow.
                $filledGroupName = empty($row['group_name']) && $message['group_name'] !== '';
                if ($filledGroupName) $row['group_name'] = $message['group_name'];
                $filledSenderName = empty($row['sender_name']) && $message['sender_name'] !== '';
                if ($filledSenderName) $row['sender_name'] = $message['sender_name'];
                if ($filledGroupName && ($row['taskId'] ?? null) === null
                    && in_array($row['status'] ?? '', ['PENDING', 'IGNORED'], true)
                    && ($row['errorCode'] ?? null) !== 'OPERATOR_IGNORED') {
                    [$binding, $reason] = self::resolveBinding($state, $row);
                    $row['salespersonId'] = $binding['salespersonId'] ?? null;
                    $row['status'] = $reason === null ? 'PENDING' : 'IGNORED';
                    $row['errorMessage'] = $reason;
                    $row['errorCode'] = null;
                    $row['updatedAt'] = date(DATE_ATOM);
                }
                if ($filledGroupName || $filledSenderName) $state['wechatInbox'][$id] = $row;
            }
            $result = ['duplicate'=>$duplicate, 'message'=>self::publicRow($state, $row)];
            return $state;
        });
        return $result;
    }

    /** Parse a durable automatic receipt outside the root JSON write lock, then commit against its captured binding. */
    public function processAutomatic(string $id,array $snapshot):bool
    {
        $row=$snapshot['wechatInbox'][$id]??null;
        if(!is_array($row)||empty($row['automaticQueued'])||($row['status']??null)!=='QUEUED'||($row['taskId']??null)!==null)return false;
        $row=self::row($snapshot,$id);$task=null;
        try{
            [$binding,$reason]=self::eligibility($snapshot,$row);
            if($reason!==null)throw new QuickParseException($reason,'WECHAT_REVIEW_UNAVAILABLE',409);
            if(($binding['revision']??null)!==($row['bindingRevision']??null)||($binding['generation']??null)!==($row['bindingGeneration']??null))throw new QuickParseException('微信消息的业务员绑定已变更','WECHAT_BINDING_CHANGED',409);
            self::authorize($snapshot);
            AccountDirectory::writable($snapshot['_account']);
            MembershipEntitlements::assertSnapshotFeature($snapshot,'AUTO_PROCESS');
            if(RecordingStatus::rejection()!==null)return false;
            [$task]=self::prepareReview($snapshot,$row,['lotteryCode'=>$binding['lotteryCode']??null]);
            $completed=false;
            $this->store->update(function(array $state)use($id,$task,$row,&$completed){
                $current=$state['wechatInbox'][$id]??null;
                if(!is_array($current)||empty($current['automaticQueued'])||($current['status']??null)!=='QUEUED'||($current['taskId']??null)!==null)return $state;
                [$fresh,$reason]=self::eligibility($state,$current);
                if($reason!==null)throw new QuickParseException($reason,'WECHAT_REVIEW_UNAVAILABLE',409);
                if(($fresh['revision']??null)!==($row['bindingRevision']??null)||($fresh['generation']??null)!==($row['bindingGeneration']??null))throw new QuickParseException('微信消息的业务员绑定已变更','WECHAT_BINDING_CHANGED',409);
                self::authorize($state);
                AccountDirectory::writable($state['_account']);
                MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');
                if(RecordingStatus::rejection()!==null)return $state;
                $queued=(new QuickTaskService($this->store))->enqueueInSnapshot($state,$this->owner,$task,$id);
                $current['taskId']=$queued['taskId'];$current['attempt']=1;$current['status']='QUEUED';unset($current['automaticQueued']);
                $current['bindingRevision']=$fresh['revision'];$current['bindingGeneration']=$fresh['generation']??null;$current['errorCode']=null;$current['errorMessage']=null;$current['updatedAt']=date(DATE_ATOM);
                $state['wechatInbox'][$id]=$current;$completed=true;return $state;
            });
            return $completed;
        }catch(AccountException|QuickParseException|\InvalidArgumentException $e){
            if($e instanceof QuickParseException&&$e->errorCode==='QUICK_QUEUE_FULL')return false;
            $this->store->update(function(array $state)use($id,$e){
                $current=$state['wechatInbox'][$id]??null;
                if(!is_array($current)||empty($current['automaticQueued'])||($current['status']??null)!=='QUEUED'||($current['taskId']??null)!==null)return $state;
                $needsPlay=$e instanceof QuickParseException&&in_array($e->errorCode,['PLAY_REQUIRED','PLAY_SUBTYPE_REQUIRED'],true);
                $current['status']=$needsPlay?'PENDING':'FAILED';unset($current['automaticQueued']);
                $current['errorCode']=$e instanceof QuickParseException?$e->errorCode:($e instanceof AccountException?$e->errorCode:'VALIDATION');
                $current['errorMessage']=$e->getMessage();$current['updatedAt']=date(DATE_ATOM);$state['wechatInbox'][$id]=$current;return $state;
            });
            return true;
        }
    }

    public function listing(mixed $before, mixed $wx=null, mixed $exceptions=null, mixed $person=null): array
    {
        $state = $this->store->read();
        self::authorize($state);
        $rows = $state['wechatInbox'];
        if ($wx) $rows = array_filter($rows, fn($r)=>$r['wx_account']===$wx);
        if ($person!==null && $person!=='') $rows=array_filter($rows,fn($row)=>($row['salespersonId']??null)===$person);
        if ($exceptions==='1') $rows = array_filter($rows, fn($r)=>in_array($r['status'],['FAILED','IGNORED','RECALL_PENDING','RECALL_UNMATCHED'],true)||!empty($r['duplicates']));
        uasort($rows, fn($a, $b) => [$b['createdAt'], $b['id']] <=> [$a['createdAt'], $a['id']]);
        if ($before !== null) {
            if (!is_string($before)) throw new \InvalidArgumentException('收件游标无效');
            self::row($state, $before);
            $offset = array_search($before, array_keys($rows), true);
            if ($offset===false) throw new \InvalidArgumentException('收件游标已变化');
            $rows = array_slice($rows, $offset + 1, null, true);
        }
        $page = array_slice($rows, 0, self::PAGE_SIZE);
        return ['items'=>array_values(array_map(fn($row) => self::publicRow($state, $row), $page)),
            'nextCursor'=>count($rows) > self::PAGE_SIZE ? array_key_last($page) : null];
    }

    public function detail(string $id): array
    {
        $state = $this->store->read();
        self::authorize($state);
        return self::publicRow($state, self::row($state, $id));
    }

    /**
     * Operator-driven revocation of one recall row. Automatic runs already
     * committed at ingest; this covers manual imports and deferred decisions.
     */
    public function recall(string $id): array
    {
        $result = null;
        $this->store->update(function (array $state) use ($id, &$result) {
            self::authorize($state);
            $row = self::row($state, $id);
            if (!WechatRecallService::isRecall($row)) {
                throw new QuickParseException('该收件记录不是撤回事件', 'WECHAT_RECALL_INVALID', 422);
            }
            $result = WechatRecallService::apply($state, $this->owner, $id, true);
            $result['message'] = self::publicRow($state, $state['wechatInbox'][$id]);
            return $state;
        });
        return $result;
    }

    public function groups(mixed $wx): array
    {
        $wx = self::identifier($wx,'微信账号');
        $state = $this->store->read();
        self::authorize($state);
        $groups=WechatWatch::reconcile($state,$wx);
        $today=['received'=>0,'recorded'=>0,'failed'=>0];
        foreach ($groups as &$g) $g+=$today;
        unset($g);
        foreach ($state['wechatInbox'] as $row) {
            if ($row['wx_account']!==$wx) continue;
            $key=ParserRuleConfig::digest([$wx,$row['salespersonId']??null]);
            $current=substr($row['createdAt'],0,10)===date('Y-m-d');
            foreach (['received'=>true,'recorded'=>$row['status']==='RECORDED','failed'=>$row['status']==='FAILED'] as $field=>$yes) {
                if (!$yes) continue;
                if (isset($groups[$key]) && $groups[$key]['group_id']===$row['group_id']) $groups[$key][$field]++;
                if ($current && ($field!=='recorded'||!empty($row['automatic']))) $today[$field]++;
            }
        }
        $observed=[];
        foreach ($state['wechatGroups'] as $g) {
            if ($g['wx_account']===$wx && !empty($g['observed'])) $observed[$g['group_id']]=$g['group_name'];
        }
        return ['items'=>array_values($groups),'today'=>$today,'accountId'=>$this->owner,'observed'=>$observed,'watchVersion'=>1];
    }

    public function discover(array $input,string $source): array
    {
        $wx=self::identifier($input['wx_account']??null,'微信账号');
        $rooms=$input['rooms']??null;
        if (!is_array($rooms) || !array_is_list($rooms) || count($rooms)>5000) throw new \InvalidArgumentException('群列表无效');
        $start=$input['startedAt']??time();
        if (!is_int($start) || $start<1 || $start>time()+90) throw new \InvalidArgumentException('监听时间无效');
        $this->store->update(function(array $state) use ($wx,$rooms,$source,$start) {
            self::authorize($state);
            foreach ($rooms as $room) {
                $id=self::identifier($room['group_id']??null,'群 ID',true);
                $name=trim(self::text($room['group_name']??null,'群名',128));
                if (self::screenGroup($id)) throw new \InvalidArgumentException('历史来源不能监听');
                $key=ParserRuleConfig::digest([$wx,$id]);
                $old=$state['wechatGroups'][$key]??[];
                // Accept the room when it maps to an active salesperson either by
                // group_name or by a preconfigured wechatGroupId. The hook channel
                // may deliver placeholder or empty names before the protocol
                // service resolves them; the group_id binding keeps the room alive.
                if (!$old && !self::matchingPeople($state,$name) && !self::matchingPeopleByGroupId($state,$id)) continue;
                $state['wechatGroups'][$key]=['wx_account'=>$wx,'group_id'=>$id,'group_name'=>$name,'observed'=>true,
                    'mode'=>'enabled','source'=>$source]+$old;
            }
            WechatWatch::reconcile($state,$wx,$start);
            return $state;
        });
        return $this->groups($wx);
    }

    private static function fallbackPlay(mixed $code): ?string
    {
        if ($code===null || $code==='') return null;
        if (!is_string($code) || !in_array($code,PlayRules::codes(),true)) {
            throw new QuickParseException('请选择有效的具体玩法','PLAY_INVALID',422);
        }
        return $code;
    }

    public function saveGroup(array $input): array
    {
        $wx=self::identifier($input['wx_account']??null,'微信账号');
        $all=($input['all']??false)===true;
        $person=$all ? null : self::identifier($input['salespersonId']??null,'业务员');
        $mode=$input['mode']??null;
        $auto=$input['autoSubmit']??null;
        $hasLottery=array_key_exists('lotteryCode',$input);
        $lotteryCode=$hasLottery?$input['lotteryCode']:null;
        if ($lotteryCode==='') $lotteryCode=null;
        $hasPlay=array_key_exists('fallbackPlayCode',$input);
        $play=self::fallbackPlay($input['fallbackPlayCode']??null);
        if (($mode===null && $auto===null && !$hasLottery && !$hasPlay) || ($hasPlay && $all) || ($mode!==null && !in_array($mode,['enabled','paused','stopped'],true))
            || ($auto!==null && (!is_bool($auto) || ($all && $hasLottery)))
            || ($hasLottery && ($all || !in_array($lotteryCode,[null,'MACAU','HONGKONG','MIXED'],true)))) {
            throw new \InvalidArgumentException('监听设置或群彩种无效');
        }
        $this->store->update(function(array $state) use ($wx,$all,$person,$mode,$auto,$hasLottery,$lotteryCode,$hasPlay,$play,$input) {
            self::authorize($state);
            if ($auto || $hasPlay) MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');
            $found=false;
            foreach (WechatWatch::reconcile($state,$wx) as $key=>$watch) {
                if ($person!==null && $watch['salespersonId']!==$person) continue;
                $found=true;
                if (($auto!==null || $hasLottery || $hasPlay) && !$all && (!$watch['group_id'] || $watch['group_id']!==($input['group_id']??null)
                    || $watch['generation']!==($input['generation']??null))) {
                    throw new QuickParseException('群匹配或设置已变化，请刷新','WECHAT_BINDING_CHANGED',409);
                }
                $effectiveLottery=$hasLottery?$lotteryCode:($watch['lotteryCode']??null);
                // If automatic recording is enabled without an explicit market,
                // use Macau as the default and persist that binding. An explicit
                // empty selection still clears the binding until the next enable.
                if ($auto===true && $effectiveLottery===null) $effectiveLottery='MACAU';
                $next=$watch;
                if ($mode!==null) $next['mode']=$mode;
                if ($hasLottery || ($auto===true && ($watch['lotteryCode']??null)===null)) $next['lotteryCode']=$effectiveLottery;
                if ($hasPlay) $next['fallbackPlayCode']=$play;
                // Never apply a changed default to messages from the old generation.
                if ($next['lotteryCode']!==$watch['lotteryCode'] || $next['fallbackPlayCode']!==$watch['fallbackPlayCode']) {
                    $next['autoSubmit']=false;
                    $next['autoSince']=null;
                }
                if ($auto!==null && $auto!==$next['autoSubmit']) {
                    $next['autoSubmit']=$auto;
                    // The source timestamps have second precision. Keep the transition second for review.
                    $next['autoSince']=$auto ? time()+1 : null;
                }
                if ($next!==$watch) WechatWatch::rotate($next);
                $state['wechatWatches'][$key]=$next;
            }
            if (!$found && $person!==null) throw new \InvalidArgumentException('业务员不存在或已停用');
            return $state;
        });
        return $this->groups($wx);
    }

    public function bindings(): array
    {
        $state = $this->store->read();
        self::authorize($state);
        $observed=array_filter($state['wechatGroups']??[],static fn($group)=>!empty($group['observed']));
        $accounts=array_values(array_unique(array_column($observed,'wx_account')));
        sort($accounts,SORT_STRING);
        return ['wechatAccounts'=>$accounts,'items'=>array_values($state['wechatBindings']), 'salespersons'=>array_values(array_map(
            fn($person) => ['id'=>(string)$person['id'], 'name'=>$person['name']],
            array_filter($state['salespersons'], [self::class, 'activePerson'])
        ))];
    }

    public function saveBinding(array $input): array
    {
        $wx = self::identifier($input['wx_account']??null,'微信账号');
        $group = self::identifier($input['group_id'] ?? null, '群 ID', true);
        $sender = self::identifier($input['sender_id'] ?? null, '发送人 ID');
        $person = self::identifier($input['salespersonId'] ?? null, '业务员 ID');
        $enabled = $input['enabled'] ?? null;
        $autoSubmit = $input['autoSubmit'] ?? false;
        if (!is_bool($enabled)) throw new \InvalidArgumentException('绑定状态须为布尔值');
        if (!is_bool($autoSubmit)) throw new \InvalidArgumentException('自动录单开关须为布尔值');
        if ($enabled && $autoSubmit && self::screenGroup($group)) throw new \InvalidArgumentException('本机窗口识别消息需要人工审核');
        $key = self::bindingKey($wx, $group, $sender);
        $result = null;
        $this->store->update(function (array $state) use ($wx, $group, $sender, $person, $enabled, $autoSubmit, $key, &$result) {
            self::authorize($state);
            if ($autoSubmit) MembershipEntitlements::assertSnapshotFeature($state, 'AUTO_PROCESS');
            $existing = $state['wechatBindings'][$key] ?? null;
            if ($enabled ? self::person($state, $person) === null : ($existing['salespersonId'] ?? null) !== $person) {
                throw new QuickParseException('请选择当前账号下的有效业务员或已有绑定', 'WECHAT_SALESPERSON_UNAVAILABLE', 422);
            }
            if ($existing !== null && ($existing['matchMode'] ?? null) !== 'EXACT_GROUP_NAME'
                && $existing['salespersonId'] === $person && $existing['enabled'] === $enabled && ($existing['autoSubmit']??false) === $autoSubmit) {
                $result = $existing;
                return $state;
            }
            $result = ['wx_account'=>$wx, 'group_id'=>$group, 'sender_id'=>$sender, 'salespersonId'=>$person, 'enabled'=>$enabled, 'autoSubmit'=>$autoSubmit,
                'revision'=>($existing['revision'] ?? 0) + 1, 'generation'=>bin2hex(random_bytes(16)), 'updatedAt'=>date(DATE_ATOM)];
            $state['wechatBindings'][$key] = $result;
            return $state;
        });
        return $result;
    }

    public function deleteBinding(string $key): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $key)) throw new \InvalidArgumentException('绑定标识无效');
        $result = null;
        $this->store->update(function (array $state) use ($key, &$result) {
            self::authorize($state);
            $existing = $state['wechatBindings'][$key] ?? null;
            if (!is_array($existing)) throw new QuickParseException('微信绑定不存在', 'WECHAT_BINDING_NOT_FOUND', 404);
            unset($state['wechatBindings'][$key]);
            $result = ['deleted'=>true, 'group_id'=>$existing['group_id'], 'sender_id'=>$existing['sender_id']];
            return $state;
        });
        return $result;
    }

    public function preview(string $id, array $input): array
    {
        $state = $this->store->read();
        self::authorize($state);
        $row = self::row($state, $id);
        $row['automatic'] = false;
        [, $preview, $check] = self::prepareReview($state, $row, $input);
        return ['preview'=>$preview, 'reviewCheck'=>$check];
    }

    public function approve(string $id, array $input): array
    {
        $quick = new QuickTaskService($this->store);
        $result = null;
        $this->store->update(function (array $state) use ($id, $input, $quick, &$result) {
            self::authorize($state);
            MembershipEntitlements::assertSnapshotFeature($state, 'AUTO_PROCESS');
            $row = self::row($state, $id);
            if ($row['taskId'] !== null && ($row['status'] ?? null) !== 'FAILED') {
                $result = self::publicRow($state, $row);
                return $state;
            }
            if (($paused = RecordingStatus::rejection()) !== null) {
                throw new QuickParseException($paused['message'], 'ORDER_RECORDING_PAUSED', 409);
            }
            $provided = $input['reviewCheck'] ?? null;
            if (!is_string($provided) || !preg_match('/^[a-f0-9]{64}$/D', $provided)) {
                throw new QuickParseException('请先预览并核对消息', 'QUICK_PREVIEW_REQUIRED', 409);
            }
            $row['automatic'] = false;
            [$task, , $check] = self::prepareReview($state, $row, $input);
            if (!hash_equals($check, $provided)) {
                throw new QuickParseException('期次、绑定或解析结果已变化，请重新预览', 'QUICK_PREVIEW_CHANGED', 409);
            }
            $queued = $quick->enqueueInSnapshot($state, $this->owner, $task, $id);
            $row['taskId'] = $queued['taskId'];
            $row['attempt'] = ($row['attempt'] ?? 0) + 1;
            $row['salespersonId'] = $task['salespersonId'];
            [$binding] = self::eligibility($state,$row);
            $row['bindingRevision'] = $binding['revision'];
            $row['bindingGeneration'] = $binding['generation']??null;
            $row['status'] = 'QUEUED';
            $row['errorCode'] = null;
            $row['errorMessage'] = null;
            $row['updatedAt'] = date(DATE_ATOM);
            $stored=$row;
            if(!array_key_exists('content',$state['wechatInbox'][$id]))unset($stored['content']);
            $state['wechatInbox'][$id] = $stored;
            $result = self::publicRow($state, $row);
            return $state;
        });
        return $result;
    }

    public function ignore(string $id, array $input = []): array
    {
        $result = null;
        $this->store->update(function (array $state) use ($id, &$result) {
            self::authorize($state);
            $row = self::row($state, $id);
            if (in_array($row['status'], ['QUEUED','RECORDED','RECALL_PENDING','RECALL_UNMATCHED','RECALLED'], true)) {
                throw new QuickParseException('已进入录单流程的消息不能忽略', 'WECHAT_REVIEW_LOCKED', 409);
            }
            if (($row['taskId']??null) !== null && ($row['status']??null) !== 'FAILED') {
                throw new QuickParseException('消息已有进行中的任务', 'WECHAT_REVIEW_LOCKED', 409);
            }
            $row['status'] = 'IGNORED';
            $row['errorCode'] = 'OPERATOR_IGNORED';
            $row['errorMessage'] = '操作员已忽略此消息';
            $row['updatedAt'] = date(DATE_ATOM);
            $stored=$row;
            if(!array_key_exists('content',$state['wechatInbox'][$id]))unset($stored['content']);
            $state['wechatInbox'][$id] = $stored;
            $result = self::publicRow($state, $row);
            return $state;
        });
        return $result;
    }

    /**
     * Apply a source-delivered recall without operator input, using exactly the
     * same binding generation and auto-submit window that authorised the
     * original automatic order. Anything else stays PENDING for review.
     *
     * The recall row is written into the state before this runs, so the state
     * passed here already carries the row that is being applied.
     */
    private function autoRecall(array &$state, string $id, ?array $binding, mixed $generation): void
    {
        if (!is_array($binding)) return;
        $row = $state['wechatInbox'][$id] ?? null;
        if (!is_array($row)) return;
        if (($row['source'] ?? '') === '' || $row['source'] === 'manual') return;
        if (($binding['autoSubmit'] ?? false) !== true || ($binding['mode'] ?? '') !== 'enabled') return;
        if ($generation !== ($binding['generation'] ?? null)) return;
        if ($row['msg_time'] < ($binding['autoSince'] ?? 0)) return;
        WechatRecallService::apply($state, $this->owner, $id);
    }

    private static function prepareReview(array $state, array $row, array $input): array
    {
        MembershipEntitlements::assertSnapshotFeature($state, 'AUTO_PROCESS');
        [$binding, $reason] = self::eligibility($state, $row);
        $retryable = $row['status'] === 'FAILED';
        if (($row['taskId'] !== null && !$retryable) || (!empty($row['automaticQueued']) && ($row['status']!=='QUEUED' || empty($row['automatic']))) || $row['status']==='RECALLED' || WechatRecallService::isRecall($row) || $reason !== null) {
            throw new QuickParseException($reason ?? '这条消息已提交审核', 'WECHAT_REVIEW_UNAVAILABLE', 409);
        }
        $person = self::person($state, $binding['salespersonId']);
        if (($person['accountType'] ?? '') === 'ADMIN_REPLENISHMENT') MembershipEntitlements::assertSnapshotFeature($state, 'ADMIN_REPLENISHMENT');
        $boundMarket=($row['bindingMode']??'')==='GROUP_NAME'?($binding['lotteryCode']??null):null;
        $requestedMarket=$input['lotteryCode']??null;
        if ($boundMarket==='MIXED') {
            if ($requestedMarket!=='MIXED') throw new QuickParseException('群已设为港澳混合，请使用混合地区审核','WECHAT_LOTTERY_CHANGED',409);
            $market='MACAU'; // Parser bootstrap only; every parsed segment must carry explicit region evidence.
            $marketMode='MIXED';
        } elseif (in_array($boundMarket,['MACAU','HONGKONG'],true)) {
            $market=$boundMarket;
            if ($requestedMarket!==null && QuickParser::market($requestedMarket)!==$boundMarket) {
                throw new QuickParseException('审核彩种与群设置不一致','WECHAT_LOTTERY_CHANGED',409);
            }
            $marketMode=$boundMarket;
        } else {
            if (!is_string($requestedMarket) || trim($requestedMarket)==='') {
                throw new QuickParseException('请明确选择澳门、香港或港澳混合','WECHAT_LOTTERY_REQUIRED',422);
            }
            if ($requestedMarket==='MIXED') { $market='MACAU'; $marketMode='MIXED'; }
            else { $market=QuickParser::market($requestedMarket); $marketMode=$market; }
        }
        // The sender cannot choose a group default. Manual review can override it for this one message.
        $defaultPlay=($row['bindingMode']??'')==='GROUP_NAME'?($binding['fallbackPlayCode']??null):null;
        if (empty($row['automatic']) && array_key_exists('fallbackPlayCode',$input)) $defaultPlay=$input['fallbackPlayCode'];
        $defaultPlay=self::fallbackPlay($defaultPlay);
        $task = ['taskId'=>'wechat_'.$row['id'].'_'.(($row['attempt'] ?? 0) + 1), 'rawText'=>$row['content'], 'salespersonId'=>$binding['salespersonId'],
            'sourceLotteryCode'=>$market, 'fallbackLotteryCode'=>$market, 'wechatMarketMode'=>$marketMode,
            'fallbackPlayCode'=>$defaultPlay, 'requireExplicitPlay'=>$defaultPlay===null,
            'sourceIssueNumber'=>IssueCatalog::current($state, $market)['issueNumber'], 'autoRegionDetect'=>true];
        $parsed = QuickParser::parse(ParserRuleRuntime::pin($state, microtime(true)), $person, $task);
        QuickTaskService::assertReviewable($parsed);
        if ($marketMode==='MIXED') {
            foreach ($parsed['segments'] as $segment) {
                if (empty($segment['regionExplicit']) || !in_array($segment['lotteryCode']??null,['MACAU','HONG_KONG'],true)) {
                    throw new QuickParseException('港澳混合群的每个下注片段都必须明确标注澳门或香港','WECHAT_REGION_REQUIRED',422);
                }
            }
        } elseif (in_array($boundMarket,['MACAU','HONGKONG'],true)) {
            foreach ($parsed['groups'] as $group) {
                if (QuickParser::market($group['lotteryCode']??null)!==$boundMarket) {
                    throw new QuickParseException('下注内容含有与群彩种设置不一致的地区','WECHAT_LOTTERY_MISMATCH',422);
                }
            }
        }
        foreach ($parsed['groups'] as $group) {
            $issue = IssueCatalog::current($state, $group['lotteryCode']);
            if (!empty($row['automatic'])) { self::checkPeriod($row, $issue); $task['wechatPeriods'][$group['lotteryCode']]=$issue['issueNumber']; }
            if ($issue['status'] !== 'OPEN') {
                throw new QuickParseException('当前期不接受录单', 'ISSUE_CLOSED', 409);
            }
        }
        $preview = $parsed['preview'];
        $preview['selectionPlayCodes']=[];
        foreach ($parsed['segments'] as $segment) {
            foreach ($segment['items'] as $_) $preview['selectionPlayCodes'][]=$segment['playCode'];
        }
        $task['previewCheck'] = $preview['previewCheck'];
        $check = ParserRuleConfig::digest([$task, $binding['revision'], $binding['generation']??null]);
        return [$task, $preview, $check];
    }

    private static function checkPeriod(array $row, array $issue): void
    {
        $start = isset($issue['openAt']) ? IssueSchedule::timestamp($issue['openAt'])->getTimestamp() : null;
        $end = IssueSchedule::timestamp($issue['drawAt'])->getTimestamp();
        if ($issue['status']!=='OPEN' || !$start || $row['msg_time']<$start || $row['msg_time']>time() || time()>=$end) {
            throw new QuickParseException('消息跨期、已封盘或开盘时间不明确，请人工核对','WECHAT_PERIOD_INVALID',409);
        }
    }

    public static function assertQueuedBinding(array $state, array $task): void
    {
        self::authorize($state);
        $row = self::row($state, $task['wechatInboxId']);
        [$binding, $reason] = self::eligibility($state, $row);
        MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');
        if (!empty($row['automatic'])) {
            $key = ParserRuleConfig::digest([$row['wx_account'],$row['group_id']]);
            if (($row['bindingMode']??'')!=='GROUP_NAME' || empty($binding['autoSubmit']) || $binding['mode']!=='enabled' || $row['msg_time']<$binding['autoSince']) throw new QuickParseException('监听或自动录单已关闭','WECHAT_BINDING_CHANGED',409);
            if (($task['input']['fallbackPlayCode']??null)!==($binding['fallbackPlayCode']??null)) {
                throw new QuickParseException('群默认玩法已变化，请重新审核','WECHAT_BINDING_CHANGED',409);
            }
            $marketMode=$binding['lotteryCode']??null;
            if (!in_array($marketMode,['MACAU','HONGKONG','MIXED'],true)
                || ($task['input']['wechatMarketMode']??null)!==$marketMode
                || ($marketMode!=='MIXED' && QuickParser::market($task['input']['sourceLotteryCode']??null)!==$marketMode)
                || ($marketMode==='MIXED' && QuickParser::market($task['input']['sourceLotteryCode']??null)!=='MACAU')) {
                throw new QuickParseException('群彩种设置已变化，请重新审核','WECHAT_LOTTERY_CHANGED',409);
            }
            $periods=$task['input']['wechatPeriods']??null;
            $periodMarkets=is_array($periods)?array_keys($periods):[];
            $allowedMarkets=$marketMode==='MIXED'?['MACAU','HONGKONG']:[$marketMode];
            if (!$periodMarkets || array_diff($periodMarkets,$allowedMarkets)
                || ($marketMode!=='MIXED' && $periodMarkets!==[$marketMode])
                || array_filter(is_array($periods)?$periods:[],fn($number)=>!is_string($number)||$number==='')
                || self::screenGroup($row['group_id']) || empty($row['source']) || $row['source']==='manual') {
                throw new QuickParseException('自动任务来源或期次未确认，请人工审核','WECHAT_PERIOD_INVALID',409);
            }
            foreach ($periods as $market=>$number) {
                $issue = IssueCatalog::current($state,$market);
                if ($number!==$issue['issueNumber']) throw new QuickParseException('当前期已变化','ISSUE_CHANGED',409);
                self::checkPeriod($row,$issue);
            }
        }
        if ($row['taskId'] !== $task['taskId'] || $row['status'] !== 'QUEUED' || $reason !== null
            || ($row['bindingGeneration']??null) !== ($binding['generation']??null)
            || $binding['salespersonId'] !== $task['salespersonId'] || $binding['revision'] !== $row['bindingRevision']) {
            throw new QuickParseException($reason ?? '微信消息的业务员绑定已变更', 'WECHAT_BINDING_CHANGED', 409);
        }
    }

    public static function finishTask(array &$state, array $task): void
    {
        $id = $task['wechatInboxId'];
        if (($state['wechatInbox'][$id]['taskId'] ?? null) !== $task['taskId']) return;
        $row = &$state['wechatInbox'][$id];
        $row['status'] = $task['status'] === 'SUCCESS' ? 'RECORDED' : 'FAILED';
        $row['orderIds'] = $task['orderIds'];
        $row['errorCode'] = $task['errorCode'];
        $row['errorMessage'] = $task['errorMessage'];
        $row['updatedAt'] = $task['updatedAt'];
    }

    private static function authorize(array $state): void
    {
        MembershipEntitlements::assertSnapshotFeature($state, 'WECHAT_AUTOMATION');
        $account = $state['_account'];
        $account['permissions'] = $state['_entitlements']['permissions'];
        BusinessAccess::assertAllowed($account, '/wechat/inbox', 'GET');
    }

    private static function row(array $state, string $id): array
    {
        $row=$state['wechatInbox'][$id] ?? throw new QuickParseException('微信收件记录不存在', 'WECHAT_INBOX_NOT_FOUND', 404);
        if(!array_key_exists('content',$row))$row['content']=WechatInboxBodyStore::content((string)$state['_account']['id'],$row,$state['_wechatBodyPath']??null);
        return $row;
    }

    private static function publicRow(array $state, array $row): array
    {
        if(!array_key_exists('content',$row))$row['content']=WechatInboxBodyStore::content((string)$state['_account']['id'],$row,$state['_wechatBodyPath']??null);
        [$binding, $reason] = self::eligibility($state, $row);
        if (WechatRecallService::isRecall($row)) {
            // A withdrawal row is a decision record, never a bet: its status is
            // owned by WechatRecallService and must not be re-derived from the
            // text-message binding rules below.
            $row['recallTarget'] ??= null;
            $row['recalledAt'] ??= null;
            $row['targetReceiptId'] ??= null;
            $row['reviewable'] = false;
            if ($binding !== null && $binding['salespersonId'] === ($row['salespersonId'] ?? null)) {
                $row['bindingMode'] ??= $binding['matchMode'] ?? 'MANUAL';
            }
            unset($row['payloadDigest'], $row['bindingRevision'], $row['raw_xml']);
            return $row;
        }
        if ($row['taskId'] === null && ($row['errorCode'] ?? null) !== 'OPERATOR_IGNORED') {
            if ($reason === null && $row['status'] === 'IGNORED') {
                $row['status'] = 'PENDING';
                $row['errorMessage'] = null;
            } elseif ($reason !== null && $row['status'] === 'PENDING') {
                $row['status'] = 'IGNORED';
                $row['errorMessage'] = $reason;
            }
            if ($row['status'] === 'PENDING') $row['salespersonId'] = $binding['salespersonId'];
        } elseif ($row['status'] === 'QUEUED' && !isset($state['quickTasks'][hash('sha256', $state['_account']['id'].':'.$row['taskId'])])) {
            $row['status'] = 'FAILED';
            $row['errorMessage'] = '关联快记任务已清理';
        }
        if ($binding !== null && $binding['salespersonId'] === $row['salespersonId']) {
            $row['bindingMode'] ??= $binding['matchMode'] ?? 'MANUAL';
        }
        $row['reviewable'] = in_array($row['status'], ['PENDING','FAILED'], true) && $reason === null;
        $row['recallTarget'] ??= null;
        $row['recalledAt'] ??= null;
        $row['targetReceiptId'] ??= null;
        unset($row['payloadDigest'], $row['bindingRevision'], $row['raw_xml']);
        return $row;
    }

    private static function eligibility(array $state, array $message): array
    {
        if (($message['errorCode'] ?? null) === 'OPERATOR_IGNORED') return [null, '操作员已忽略此消息'];
        if (($message['bindingMode']??'')==='GROUP_NAME') return WechatWatch::binding($state,$message);
        $binding = $state['wechatBindings'][self::bindingKey($message['wx_account'], $message['group_id'], $message['sender_id'])] ?? null;
        if (WechatRecallService::isRecall($message)) {
            // Recall rows are joined to their target by message id, not by text
            // review. Their binding only labels ownership for the audit trail.
            if (!($binding['enabled'] ?? false)) return [$binding, '撤回事件未绑定业务员'];
            return [$binding, null];
        }
        return self::checkBinding($state, $message, $binding);
    }

    private static function checkBinding(array $state, array $message, ?array $binding): array
    {
        if (!($binding['enabled'] ?? false)) return [null, '该群发送人尚未启用业务员绑定'];
        $person = self::person($state, $binding['salespersonId']);
        if ($person === null) return [null, '绑定的业务员已停用或不存在'];
        $groupName = $message['group_name'] ?? '';
        if (($binding['matchMode'] ?? null) === 'EXACT_GROUP_NAME' && $groupName !== '') {
            $matches = self::matchingPeople($state, $groupName);
            if (count($matches) !== 1 || (string)$matches[0]['id'] !== $binding['salespersonId']) {
                return [null, '群名或业务员已变更，请核对业务员绑定'];
            }
        }
        if ($message['msg_type'] !== 1) return [$binding, '当前仅支持文本消息审核'];
        return [$binding, null];
    }

    private static function resolveBinding(array &$state, array $message): array
    {
        $key = self::bindingKey($message['wx_account'], $message['group_id'], $message['sender_id']);
        $existing = $state['wechatBindings'][$key] ?? null;
        if ($existing !== null) return self::checkBinding($state, $message, $existing);

        $groupName = trim($message['group_name']);
        if ($groupName === '') return [null, '群名缺失，无法自动匹配业务员'];
        $matches = self::matchingPeople($state, $groupName);
        if (count($matches) !== 1) {
            return [null, count($matches) > 1 ? '群名对应多个同名业务员，请人工配置绑定' : '群名未匹配业务员，请检查群名或手动绑定'];
        }

        $binding = ['wx_account'=>$message['wx_account'], 'group_id'=>$message['group_id'], 'sender_id'=>$message['sender_id'],
            'salespersonId'=>(string)$matches[0]['id'], 'enabled'=>true, 'autoSubmit'=>false,
            'matchMode'=>'EXACT_GROUP_NAME', 'revision'=>1, 'updatedAt'=>date(DATE_ATOM)];
        $state['wechatBindings'][$key] = $binding;
        return [$binding, $message['msg_type'] === 1 ? null : '当前仅支持文本消息审核'];
    }

    private static function matchingPeople(array $state, string $groupName): array
    {
        return array_values(array_filter($state['salespersons'],
            fn($person) => self::activePerson($person) && trim($person['name'] ?? '') === $groupName));
    }

    /**
     * Find active salespersons whose pre-configured wechatGroupId matches the
     * incoming chatroom ID. Used by discover() so a hook-channel room whose
     * group name cannot be resolved (no protocol service, placeholder name) is
     * still accepted when the administrator has bound the salesperson explicitly.
     */
    private static function matchingPeopleByGroupId(array $state, string $groupId): array
    {
        return array_values(array_filter($state['salespersons'],
            fn($person) => self::activePerson($person) && trim($person['wechatGroupId'] ?? '') === $groupId));
    }

    private static function bindingKey(string $wx, string $group, string $sender): string
    {
        return ParserRuleConfig::digest([$wx, $group, $sender]);
    }

    private static function screenGroup(string $group): bool
    {
        return preg_match('/^screen_[a-f0-9]{32}@chatroom$/D', $group) === 1;
    }

    private static function activePerson(array $person): bool
    {
        return WechatWatch::active($person);
    }

    private static function person(array $state, string $id): ?array
    {
        foreach ($state['salespersons'] as $person) {
            if ((string)$person['id'] === $id && self::activePerson($person)) return $person;
        }
        return null;
    }

    private static function normalize(array $input): array
    {
        $msgId = $input['msg_id'] ?? null;
        if (!is_string($msgId) || !preg_match('/^[1-9][0-9]{0,19}$/D', $msgId)
            || (strlen($msgId) === 20 && strcmp($msgId, '18446744073709551615') > 0)) {
            throw new \InvalidArgumentException('msg_id 须为 64 位无符号整数的十进制字符串');
        }
        $type = $input['msg_type'] ?? null;
        $time = $input['msg_time'] ?? null;
        if (!is_int($type) || $type < 1 || $type > 2147483647) throw new \InvalidArgumentException('msg_type 须为正整数');
        if (!is_int($time) || $time < 1 || $time > 253402300799) throw new \InvalidArgumentException('msg_time 须为 Unix 秒时间戳');
        $content = self::text($input['content'] ?? null, 'content', 20000);
        if ($type === 1 && trim($content) === '') throw new \InvalidArgumentException('文本消息内容不能为空');
        $recall = $input['recallTarget'] ?? null;
        if ($type === 10000) {
            // The revoke target is the withdrawn message's server id. It is the
            // only key a recall can be joined on. A source that cannot parse the
            // revoke XML still delivers a valid recall row, so an absent or
            // malformed target degrades to "unmatched" instead of failing the
            // whole ingest — a rejected row would block the client's queue for
            // that room on every retry.
            if (!is_string($recall) || !preg_match('/^[1-9][0-9]{0,19}$/D', $recall)
                || (strlen($recall) === 20 && strcmp($recall, '18446744073709551615') > 0)) {
                $recall = null;
            }
        } elseif ($recall !== null) {
            throw new \InvalidArgumentException('非撤回消息不能携带 recallTarget');
        }
        return ['wx_account'=>self::identifier($input['wx_account'] ?? null, '微信账号 ID'),
            'group_id'=>self::identifier($input['group_id'] ?? null, '群 ID', true),
            'sender_id'=>self::identifier($input['sender_id'] ?? null, '发送人 ID'), 'msg_id'=>$msgId,
            'msg_type'=>$type, 'msg_time'=>$time, 'content'=>$content, 'recallTarget'=>$type === 10000 ? $recall : null,
            'group_name'=>trim(self::text($input['group_name'] ?? '', 'group_name', 128)),
            'sender_name'=>self::text($input['sender_name'] ?? '', 'sender_name', 128),
            'raw_xml'=>self::text($input['raw_xml'] ?? '', 'raw_xml', 20000)];
    }

    private static function identifier(mixed $value, string $field, bool $group = false): string
    {
        $pattern = $group ? '/^[A-Za-z0-9_.-]{1,64}@chatroom$/D' : '/^[A-Za-z0-9_.@-]{1,64}$/D';
        if (!is_string($value) || !preg_match($pattern, $value)) throw new \InvalidArgumentException($field.' 格式无效');
        return $value;
    }

    private static function text(mixed $value, string $field, int $limit): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit) {
            throw new \InvalidArgumentException($field.' 格式无效或超过长度限制');
        }
        return $value;
    }
}
