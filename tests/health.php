<?php

require_once __DIR__.'/tools.php';

$Configuration = ['Distrans' => '192.168.0.1'];
$tmp = mk_tmp_dir('persoc-health');
$bin = $tmp.'/bin';
install_mock_ip_basic($bin, 'eth0', '192.168.0.10', 'aa:bb:cc:dd:ee:01');
install_mock_ssh($bin, $tmp.'/args', $tmp.'/packet', '{"result":"ok"}');
$packets = [];
try
{
    with_path_prefix($bin, function() use ($tmp, &$packets) {
        for ($i = 0; $i < 2; ++$i)
        {
            persoc_report_health();
            $payload = str_replace("\n", "", file_get_contents($tmp.'/packet'));
            $packets[] = json_decode(explode("\v", $payload)[0], true);
        }
    });
    assert_eq($packets[0]['command'], 'report_health', 'dedicated command');
    assert_eq($packets[0]['response_ms'], null, 'no invented RTT on the first sample');
    assert_true(is_numeric($packets[1]['response_ms']), 'RTT from the preceding acknowledgement');
    assert_eq($packets[0]['metrics']['cpu_percent'], null, 'CPU initially has no delta');
    assert_eq($packets[0]['mac'], 'aa:bb:cc:dd:ee:01', 'machine identity');
    assert_true(!isset($packets[0]['users']), 'health does not change presence counters');
    echo "OK health.php (identity, counters, previous measured RTT)\n";
}
finally { rm_rf($tmp); }
