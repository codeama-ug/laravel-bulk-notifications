<?php

namespace Codeama\BulkNotifications\Benchmarks\Support;

use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Utils;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Http\HttpClientOptions;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * Runs fake-fcm-server.php in the background and creates a real Kreait Messaging client that talks to it.
 *
 * The client is built through the SDK's public Factory with a throwaway service account. Its Guzzle handler
 * rewrites every request (the OAuth token request included) to the local server, so the SDK, Guzzle and curl
 * work exactly as in production, only the network round trip to Google is replaced by a fixed latency.
 */
final class FakeFcmServer
{
    /** @var resource */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    private readonly int $port;

    public function __construct(int $latencyMs)
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__.'/fake-fcm-server.php', (string) $latencyMs],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->pipes,
        );

        if ($process === false) {
            throw new RuntimeException('Cannot start the fake FCM server.');
        }

        $this->process = $process;
        $port = (int) fgets($this->pipes[1]);

        if ($port === 0) {
            $error = stream_get_contents($this->pipes[2]);
            $this->stop();

            throw new RuntimeException("The fake FCM server did not start: $error");
        }

        $this->port = $port;
    }

    public function __destruct()
    {
        $this->stop();
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            array_map(fclose(...), $this->pipes);
            proc_close($this->process);
        }
    }

    public function messaging(): Messaging
    {
        $handler = Utils::chooseHandler();
        $port = $this->port;

        // The SDK sends HTTP/2 requests, which curl holds back for a single multiplexed connection. The fake server
        // only speaks HTTP/1.1, so it would get them one after another. As HTTP/1.1 requests, the pool sends them
        // concurrently over several connections, like the multiplexed requests to Firebase.
        $toFakeServer = static fn (RequestInterface $request, array $options): PromiseInterface => $handler(
            $request
                ->withUri($request->getUri()->withScheme('http')->withHost('127.0.0.1')->withPort($port))
                ->withProtocolVersion('1.1'),
            $options,
        );

        return (new Factory)
            ->withServiceAccount($this->serviceAccount())
            ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($toFakeServer))
            ->createMessaging();
    }

    /**
     * @return array<string, string>
     */
    private function serviceAccount(): array
    {
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $privateKey);

        return [
            'type' => 'service_account',
            'project_id' => 'bench',
            'private_key_id' => 'bench',
            'private_key' => $privateKey,
            'client_email' => 'bench@bench.iam.gserviceaccount.com',
            'client_id' => '1',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ];
    }
}
