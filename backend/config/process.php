<?php

return getenv('LOTTERY_SYNC_ENABLED')==='true' ? [
    'lottery-sync'=>['handler'=>\app\process\LotterySync::class,'count'=>1,'reloadable'=>true],
] : [];
