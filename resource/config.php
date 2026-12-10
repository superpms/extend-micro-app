<?php

return [
    // 当前微服务名称 vendor/package，与 microApp.json 的 name 一致。
    'name' => '',
    // 当前微服务接入 Key，与 server 网关登记一致。
    'api_key' => '',
    // server 网关地址与挂载前缀，用于回调 server 内部接口。
    'server' => [
        'url' => '',
        'prefix' => 'microApp',
    ],
    // 广播处理：{hook}:{lifecycle} => 实现 pms\contract\MicroAppBroadcastInterface 的类，须在 microApp.json 的 broadcasts 声明。
    'broadcast' => [],
    // 常驻任务：实现 pms\\contract\\MicroAppProcessInterface 的类，随 HTTP 服务各启动一个独立进程。
    'processes' => [],
];
