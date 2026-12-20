<?php
declare(strict_types=1);

$searchDirectory = __DIR__;
$autoloadPath = null;
for ($depth = 0; $depth < 8; ++$depth) {
    $candidate = $searchDirectory . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
    if (is_file($candidate)) {
        $autoloadPath = $candidate;
        break;
    }
    $parentDirectory = dirname($searchDirectory);
    if ($parentDirectory === $searchDirectory) {
        break;
    }
    $searchDirectory = $parentDirectory;
}
if ($autoloadPath === null) {
    fwrite(STDERR, "Could not find the consuming Composer autoloader. Run composer install in the consumer project.\n");
    exit(1);
}
require $autoloadPath;

use GouveaTech\HttpClient\ClientOptions;
use GouveaTech\HttpClient\CurlClient;
use GouveaTech\HttpClient\DestinationPolicy;
use GouveaTech\HttpClient\DnsResolverInterface;
use Nyholm\Psr7\Factory\Psr17Factory;

$socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if (!is_resource($socket)) {
    fwrite(STDERR, "Could not reserve the local example port.\n");
    exit(1);
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$separator = is_string($address) ? strrchr($address, ':') : false;
if (!is_string($address) || $separator === false) {
    fwrite(STDERR, "Could not read the local example port.\n");
    exit(1);
}
$port = (int) substr($separator, 1);
$nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$process = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/fixture.php'],
    [0 => ['file', $nullDevice, 'r'], 1 => ['file', $nullDevice, 'a'], 2 => ['file', $nullDevice, 'a']],
    $unusedPipes,
    dirname(__DIR__),
);
if (!is_resource($process)) {
    fwrite(STDERR, "Could not start the controlled example server.\n");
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
        throw new RuntimeException('The controlled example server did not become ready.');
    }

    $resolver = new class implements DnsResolverInterface {
        public function resolve(string $host): array
        {
            return $host === '127.0.0.1' ? ['127.0.0.1'] : [];
        }
    };
    $factory = new Psr17Factory();
    $client = new CurlClient(
        $factory,
        $factory,
        $factory,
        new ClientOptions(connectTimeoutMs: 500, timeoutMs: 2000),
        new DestinationPolicy(['http'], ['127.0.0.1'], [$port], false, $resolver),
    );
    $response = $client->sendRequest($factory->createRequest('GET', 'http://127.0.0.1:' . $port . '/'));
    echo $response->getStatusCode() . ' ' . (string) $response->getBody() . PHP_EOL;
} finally {
    proc_terminate($process);
    proc_close($process);
}
