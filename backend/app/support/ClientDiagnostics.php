<?php
namespace app\support;

/** Account-scoped, bounded client telemetry; never stores request bodies or credentials. */
final class ClientDiagnostics
{
    private const MAX_BATCH = 40;
    private const MAX_PER_ACCOUNT = 200;
    private const MAX_AGE_SECONDS = 604800;

    public function __construct(private JsonStore $store) {}

    /** Retain bounded, recent telemetry only; durable order and audit data are untouched. */
    public static function pruneState(array $state,?int $now=null):array
    {
        $now??=time();foreach($state['clientDiagnostics']??[] as $owner=>$rows)if(is_array($rows)){
            $next=self::pruneRows($rows,$now);if($next!==$rows)$state['clientDiagnostics'][$owner]=$next;
        }return $state;
    }
    private static function pruneRows(array $rows,int $now):array
    {
        $cutoff=$now-self::MAX_AGE_SECONDS;
        foreach($rows as $id=>$row){$date=$row['receivedAt']??($row['event']['at']??null);$timestamp=is_string($date)?strtotime($date):false;if($timestamp!==false&&$timestamp<$cutoff)unset($rows[$id]);}
        if(count($rows)>self::MAX_PER_ACCOUNT){uasort($rows,static fn(array $a,array $b):int=>strcmp((string)($a['receivedAt']??''),(string)($b['receivedAt']??'')));$rows=array_slice($rows,-self::MAX_PER_ACCOUNT,null,true);}
        return $rows;
    }

    public function ingest(string $owner, array $input, string $kind): array
    {
        if (!in_array($kind, ['client', 'image-export'], true) || !array_key_exists('events', $input) || !is_array($input['events']) || !array_is_list($input['events'])) {
            throw new \InvalidArgumentException('诊断事件格式无效');
        }
        if (count($input['events']) > self::MAX_BATCH) throw new \InvalidArgumentException('诊断事件批次过大');
        $accepted = [];
        $rows = [];
        foreach ($input['events'] as $event) {
            if (!is_array($event)) throw new \InvalidArgumentException('诊断事件必须是对象');
            $row = $kind === 'client' ? $this->clientEvent($event) : $this->imageEvent($event);
            $id = $kind === 'client' ? $this->clientId($row) : $row['eventId'];
            $accepted[] = $id;
            $rows[$id] = ['kind' => $kind, 'receivedAt' => gmdate(DATE_ATOM), 'event' => $row];
        }
        if (!$rows) return $kind === 'client'
            ? ['accepted' => 0, 'acceptedEventIds' => [], 'durableTraceIds' => []]
            : ['accepted' => 0, 'acceptedIds' => []];

        $this->store->update(function (array $state) use ($owner, $rows): array {
            $key = hash('sha256', $owner);
            $existing = is_array($state['clientDiagnostics'][$key] ?? null) ? self::pruneRows($state['clientDiagnostics'][$key],time()) : [];
            foreach ($rows as $id => $row) $existing[$id] = $row;
            $existing=self::pruneRows($existing,time());
            $state['clientDiagnostics'][$key] = $existing;
            return $state;
        });

        if ($kind === 'client') {
            $traces = [];
            foreach ($rows as $row) if (!in_array($row['event']['traceId'], $traces, true)) $traces[] = $row['event']['traceId'];
            return ['accepted' => count($rows), 'acceptedEventIds' => array_keys($rows), 'durableTraceIds' => $traces];
        }
        return ['accepted' => count($rows), 'acceptedIds' => array_keys($rows)];
    }

    private function clientEvent(array $event): array
    {
        $traceId = $this->text($event['traceId'] ?? null, '/^[A-Za-z0-9-]{16,64}$/D', 'traceId');
        $route = $this->text($event['route'] ?? null, '#^/[A-Za-z0-9/_{}-]{0,159}$#D', 'route');
        $page = $this->text($event['page'] ?? null, '#^/[A-Za-z0-9/_{}-]{0,159}$#D', 'page');
        $outcome = $this->text($event['outcome'] ?? null, '/^[A-Z0-9_:-]{1,64}$/D', 'outcome');
        $method = $this->text($event['method'] ?? null, '/^[A-Za-z0-9_:-]{1,16}$/D', 'method');
        $at = $this->date($event['at'] ?? null);
        $status = $this->integer($event['status'] ?? 0, 0, 599, 'status');
        $durationMs = $this->integer($event['durationMs'] ?? 0, 0, 86400000, 'durationMs');
        $timings = is_array($event['timings'] ?? null) ? $this->numbers($event['timings'], 'timings') : [];
        return compact('traceId', 'route', 'page', 'method', 'status', 'durationMs', 'outcome', 'at', 'timings');
    }

    private function imageEvent(array $event): array
    {
        $eventId = $this->text($event['eventId'] ?? null, '/^[A-Za-z0-9-]{16,80}$/D', 'eventId');
        $operationId = $this->text($event['operationId'] ?? null, '/^[A-Za-z0-9-]{16,80}$/D', 'operationId');
        $instanceId = $this->text($event['instanceId'] ?? null, '/^[A-Za-z0-9-]{16,80}$/D', 'instanceId');
        $stage = $this->text($event['stage'] ?? null, '/^[A-Za-z0-9_:-]{1,64}$/D', 'stage');
        $outcome = $this->text($event['outcome'] ?? null, '/^[A-Z0-9_:-]{1,64}$/D', 'outcome');
        $at = $this->date($event['at'] ?? null);
        $elapsedMs = $this->number($event['elapsedMs'] ?? 0, 0, 86400000, 'elapsedMs');
        $durationMs = $this->number($event['durationMs'] ?? 0, 0, 86400000, 'durationMs');
        $metrics = is_array($event['metrics'] ?? null) ? $this->numbers($event['metrics'], 'metrics') : [];
        return compact('eventId', 'operationId', 'instanceId', 'stage', 'outcome', 'at', 'elapsedMs', 'durationMs', 'metrics');
    }

    private function clientId(array $event): string
    { $date = new \DateTimeImmutable($event['at']); return $event['traceId'].'|'.$event['outcome'].'|'.((int)$date->format('U') * 1000 + (int)$date->format('v')); }

    private function text(mixed $value, string $pattern, string $name): string
    { if (!is_string($value) || !preg_match($pattern, $value)) throw new \InvalidArgumentException('诊断字段无效：'.$name); return $value; }

    private function date(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) throw new \InvalidArgumentException('诊断时间无效');
        try { $date = new \DateTimeImmutable($value); } catch (\Throwable) { throw new \InvalidArgumentException('诊断时间无效'); }
        $timestamp = (float)$date->format('U.u');
        if ($timestamp > time() + 86400 || $timestamp < time() - 31536000) throw new \InvalidArgumentException('诊断时间无效');
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    private function integer(mixed $value, int $min, int $max, string $name): int
    { if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/D', $value))) throw new \InvalidArgumentException('诊断字段无效：'.$name); $value=(int)$value; if ($value < $min || $value > $max) throw new \InvalidArgumentException('诊断字段越界：'.$name); return $value; }

    private function number(mixed $value, float $min, float $max, string $name): int|float
    { if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) throw new \InvalidArgumentException('诊断字段无效：'.$name); $value=(float)$value; if (!is_finite($value) || $value < $min || $value > $max) throw new \InvalidArgumentException('诊断字段越界：'.$name); return fmod($value, 1.0) === 0.0 ? (int)$value : $value; }

    private function numbers(array $values, string $name): array
    { if (count($values) > 32) throw new \InvalidArgumentException('诊断字段过多：'.$name); $out=[]; foreach ($values as $key=>$value) { if (!is_string($key) || !preg_match('/^[A-Za-z0-9_]{1,32}$/D', $key)) throw new \InvalidArgumentException('诊断字段无效：'.$name); $out[$key]=$this->number($value, 0, 86400000, $name); } return $out; }
}
