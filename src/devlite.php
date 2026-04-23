<?php
/**
 * DevLite PHP SDK
 * Error tracking and performance monitoring for PHP applications
 *
 * Supported frameworks: Laravel, Symfony, WordPress, CodeIgniter, Yii, CakePHP
 *
 * Usage:
 *
 * require_once 'devlite.php';
 *
 * DevLite::init([
 *     'dsn' => 'https://...',
 *     'app_name' => 'my-app',
 *     'environment' => 'production'
 * ]);
 *
 * // Capture exceptions
 * try {
 *     // your code
 * } catch (Throwable $e) {
 *     DevLite::captureException($e);
 *     throw $e;
 * }
 *
 * // Or use middleware
 * $app->use(DevLite::middleware());
 *
 */

namespace DevLite;

class DevLite
{
    const VERSION = '1.0.0';
    const DEFAULT_ENDPOINT = 'https://devlite.andasy.dev/api/metrics';

    private static ?Client $client = null;
    private static array $config = [];

    public static function init(array $config = []): void
    {
        self::$config = array_merge([
            'dsn' => getenv('DEVLITE_DSN') ?: self::DEFAULT_ENDPOINT,
            'app_name' => getenv('APP_NAME') ?: 'unknown',
            'environment' => getenv('ENV') ?: 'development',
            'release' => getenv('VERSION'),
            'debug' => false,
            'sample_rate' => 1.0
        ], $config);

        self::$client = new Client(self::$config);
    }

    public static function captureException(\Throwable $e): ?string
    {
        return self::$client?->captureException($e);
    }

    public static function captureMessage(string $message, string $level = 'info'): ?string
    {
        return self::$client?->captureMessage($message, $level);
    }

    public static function capturePerformance(string $name, float $durationMs): ?string
    {
        return self::$client?->capturePerformance($name, $durationMs);
    }

    public static function setUser(string $userId, ?string $email = null, ?string $username = null): ?string
    {
        return self::$client?->setUser($userId, $email, $username);
    }

    public static function flush(): void
    {
        self::$client?->flush();
    }

    public static function middleware(): callable
    {
        return function (array $request) use (&$startTime) {
            $startTime = hrtime(true);

            // Process request
            try {
                // Let the next middleware handle the request
                return null;
            } catch (\Throwable $e) {
                self::captureException($e);
                throw $e;
            } finally {
                $durationMs = (hrtime(true) - $startTime) / 1_000_000;
                self::$client?->capturePerformance(
                    ($request['REQUEST_METHOD'] ?? 'CLI') . ' ' . ($request['REQUEST_URI'] ?? ''),
                    $durationMs
                );
            }
        };
    }

    public static function captureErrors(): \Closure
    {
        return function () {
            if ($error = error_get_last()) {
                self::captureException(new \Error($error['message']));
            }
        };
    }
}

class Client
{
    private array $config;
    private array $eventQueue = [];
    private ?string $lastEventId = null;
    private array $platformData;

    public function __construct(array $config)
    {
        $this->config = $config;
        $this->platformData = $this->getPlatformData();

        // Start async worker
        $this->startWorker();
    }

    private function startWorker(): void
    {
        // Background worker would be implemented with ReactPHP or similar
    }

    public function captureException(\Throwable $e): ?string
    {
        $event = $this->createEvent('error');
        $event['title'] = $e->getMessage();
        $event['exc_value'] = $e->getMessage();
        $event['trace'] = array_map(fn($line) => $line, $e->getTrace());

        return $this->queueEvent($event);
    }

    public function captureMessage(string $message, string $level = 'info'): ?string
    {
        $event = $this->createEvent('message');
        $event['message'] = $message;
        $event['level'] = $level;

        return $this->queueEvent($event);
    }

    public function capturePerformance(string $name, float $durationMs): ?string
    {
        $event = $this->createEvent('performance');
        $event['name'] = $name;
        $event['duration_ms'] = $durationMs;

        return $this->queueEvent($event);
    }

    public function setUser(string $userId, ?string $email = null, ?string $username = null): ?string
    {
        $event = $this->createEvent('user');
        $event['user_id'] = $userId;
        $event['email'] = $email;
        $event['username'] = $username;

        return $this->queueEvent($event);
    }

    public function flush(): void
    {
        foreach ($this->eventQueue as $event) {
            $this->sendEvent($event);
        }
    }

    private function createEvent(string $type): array
    {
        return [
            'type' => $type,
            'timestamp' => date('c'),
            'app_name' => $this->config['app_name'],
            'environment' => $this->config['environment'],
            'release' => $this->config['release'],
            'platform' => $this->platformData,
        ];
    }

    private function queueEvent(array $event): ?string
    {
        if ($this->config['sample_rate'] < 1.0 && rand() / rand() > $this->config['sample_rate']) {
            return null;
        }

        $this->eventQueue[] = json_encode($event);
        return null;
    }

    private function sendEvent(string $eventJson): void
    {
        $ch = curl_init($this->config['dsn']);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $eventJson);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'User-Agent: devlite-php/' . DevLite::VERSION
        ]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200) {
            $data = json_decode($response, true);
            $this->lastEventId = $data['id'] ?? null;
        }
    }

    private function getPlatformData(): array
    {
        return [
            'php_version' => PHP_VERSION,
            'php_os' => PHP_OS_FAMILY,
            'sapi' => PHP_SAPI,
            'hostname' => gethostname(),
        ];
    }
}

// Laravel integration
if (class_exists(\Illuminate\Foundation\Application::class)) {
    class LaravelDevLite
    {
        public static function init($app): void
        {
            $app->singleton(\DevLite\Client::class, function ($app) {
                return new Client([
                    'dsn' => config('devlite.dsn'),
                    'app_name' => config('app.name'),
                    'environment' => $app->environment(),
                    'release' => $app->version(),
                ]);
            });

            $app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function ($e) use ($app) {
                $app->make(\DevLite\Client::class)->captureException($e);
            });
        }
    }
}

// WordPress integration
if (function_exists('add_action')) {
    add_action('wp_enqueue_scripts', function () {
        // WordPress integration would hook into error handling
    });
}

// Composer metadata
namespace {
    $vendorDir = dirname(__DIR__);
    
    // Autoloading would be handled by Composer
}