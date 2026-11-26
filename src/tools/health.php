<?php

require_once __DIR__.'/machine_metrics.php';

function persoc_report_health(): ?array
{
    global $Configuration;
    static $previous = [];
    static $response_ms = null;

    $identity = persoc_get_net_identity();
    if ($identity === null || empty($Configuration['Distrans']))
        return null;
    $metrics = tc_metrics_collect($previous);
    $previous = $metrics;
    $packet = ['command' => 'report_health', 'mac' => $identity['mac'], 'ip' => $identity['ip'],
        'name' => strtolower(gethostname() ?: 'unknown'), 'metrics' => $metrics,
        // Measured SSH round trip of the preceding report; never heartbeat age.
        'response_ms' => $response_ms];
    $start = microtime(true);
    $reply = send_data($Configuration['Distrans'], $packet);
    $response_ms = is_array($reply) && ($reply['result'] ?? '') === 'ok'
        ? round((microtime(true) - $start) * 1000, 2) : null;
    if ($response_ms === null)
        persoc_log('monitoring report failed (Distrans may need upgrading)', true);
    return $reply;
}
