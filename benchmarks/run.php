<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use GouveaTech\HttpClient\CurlClient;
use GouveaTech\HttpClient\DestinationPolicy;
use GouveaTech\HttpClient\DnsResolverInterface;
use Nyholm\Psr7\Factory\Psr17Factory;

$iterations = isset($argv[1]) ? filter_var($argv[1], FILTER_VALIDATE_INT) : 100;
if (!is_int($iterations) || $iterations < 1 || $iterations > 10000) {
    fwrite(STDERR, "Usage: php benchmarks/run.php [1..10000 iterations]\n");
    exit(2);
}

$socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if (!is_resource($socket)) {
    fwrite(STDERR, "Could not reserve a loopback benchmark port.\n");
    exit(1);
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
if (!is_string($address)) {
    fwrite(STDERR, "Could not read the loopback benchmark port.\n");
    exit(1);
}
$port = (int) substr(strrchr($address, ':'), 1);
$nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$process = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, dirname(__DIR__) . '/tests/Fixture/router.php'],
    [0 => ['file', $nullDevice, 'r'], 1 => ['file', $nullDevice, 'a'], 2 => ['file', $nullDevice, 'a']],
    $unusedPipes,
    dirname(__DIR__),
);
if (!is_resource($process)) {
    fwrite(STDERR, "Could not start the controlled loopback benchmark server.\n");
    exit(1);
}
try {
    $ready = false;
    for ($attempt = 0; $attempt < 100; ++$attempt) {
        $probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $errorCode, $errorMessage, 0.05);
        if (is_resource($probe)) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(20000);
    }
    if (!$ready) {
        throw new RuntimeException('Loopback benchmark server did not become ready.');
    }

    $factory = new Psr17Factory();
    $plainClient = new CurlClient($factory, $factory, $factory);
    $resolver = new class implements DnsResolverInterface {
        public function resolve(string $host): array
        {
            return $host === 'bench-policy.example' ? ['1.1.1.1'] : [];
        }
    };
    $policy = new DestinationPolicy(['https'], ['bench-policy.example'], [443], true, $resolver);
    $policyUri = $factory->createUri('https://bench-policy.example/');
    $policyStart = hrtime(true);
    for ($index = 0; $index < $iterations * 100; ++$index) {
        $policy->authorize($policyUri);
    }
    $policyElapsedMs = (hrtime(true) - $policyStart) / 1_000_000;

    $restrictedResolver = new class implements DnsResolverInterface {
        public function resolve(string $host): array
        {
            return $host === '127.0.0.1' ? ['127.0.0.1'] : [];
        }
    };
    $restricted = new DestinationPolicy(['http'], ['127.0.0.1'], [$port], false, $restrictedResolver);
    $restrictedClient = new CurlClient($factory, $factory, $factory, destinationPolicy: $restricted);
    $url = 'http://127.0.0.1:' . $port . '/binary';

    $plainStart = hrtime(true);
    for ($index = 0; $index < $iterations; ++$index) {
        $plainClient->sendRequest($factory->createRequest('GET', $url))->getBody()->close();
    }
    $plainElapsedMs = (hrtime(true) - $plainStart) / 1_000_000;

    $restrictedStart = hrtime(true);
    for ($index = 0; $index < $iterations; ++$index) {
        $restrictedClient->sendRequest($factory->createRequest('GET', $url))->getBody()->close();
    }
    $restrictedElapsedMs = (hrtime(true) - $restrictedStart) / 1_000_000;

    echo json_encode([
        'iterations_per_transfer_case' => $iterations,
        'destination_policy_checks' => $iterations * 100,
        'policy_resolution_microseconds_per_check' => round($policyElapsedMs * 10 / $iterations, 3),
        'loopback_transfer_ms_without_policy' => round($plainElapsedMs, 3),
        'loopback_transfer_ms_with_policy' => round($restrictedElapsedMs, 3),
        'peak_memory_bytes' => memory_get_peak_usage(true),
        'php_version' => PHP_VERSION,
        'curl_version' => curl_version()['version'],
        'network_scope' => 'controlled loopback only; no external latency measured',
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
}
