<?php

namespace TusPhp\Cache;

use Carbon\Carbon;
use RuntimeException;
use TusPhp\Config;

class RedisStore extends AbstractCache
{
    public const DRIVER_PHPREDIS = 'phpredis';
    public const DRIVER_PREDIS = 'predis';

    /** @var \Redis|\Predis\Client */
    protected $redis;

    /** @var string */
    protected $driver;

    /** @var array */
    protected $options = [];

    /** @var bool */
    protected $phpredisConnected = false;

    /**
     * RedisStore constructor.
     *
     * Prefers the phpredis extension. Falls back to Predis 2 or 3 when
     * phpredis is unavailable. Pass $driver to force one backend.
     *
     * @param array       $options
     * @param string|null $driver
     */
    public function __construct(array $options = [], ?string $driver = null)
    {
        $options = empty($options) ? (Config::get('redis') ?: []) : $options;
        $this->options = $options;
        $this->driver = $driver ?: $this->detectDriver();
        $this->redis = $this->connect($options);
    }

    /**
     * Get redis client.
     *
     * @return \Redis|\Predis\Client
     */
    public function getRedis()
    {
        $this->ensurePhpredisConnected();

        return $this->redis;
    }

    /**
     * Get the active Redis driver name.
     *
     * @return string
     */
    public function getDriver(): string
    {
        return $this->driver;
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $key, bool $withExpired = false)
    {
        $prefix = $this->getPrefix();

        if (false === strpos($key, $prefix)) {
            $key = $prefix . $key;
        }

        $this->ensurePhpredisConnected();

        $contents = $this->redis->get($key);
        if (null !== $contents && false !== $contents) {
            $contents = json_decode($contents, true);
        } else {
            $contents = null;
        }

        if ($withExpired) {
            return $contents;
        }

        if ( ! $contents) {
            return null;
        }

        $isExpired = Carbon::parse($contents['expires_at'])->lt(Carbon::now());

        return $isExpired ? null : $contents;
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $key, $value)
    {
        $contents = $this->get($key) ?? [];

        if (\is_array($value)) {
            $contents = $value + $contents;
        } else {
            $contents[] = $value;
        }

        $this->ensurePhpredisConnected();

        $prefixed = $this->getPrefix() . $key;
        $payload = json_encode($contents);
        $ttl = $this->getTtl();

        if (self::DRIVER_PHPREDIS === $this->driver) {
            $status = $ttl > 0
                ? $this->redis->set($prefixed, $payload, ['ex' => $ttl])
                : $this->redis->set($prefixed, $payload);
        } else {
            $status = $ttl > 0
                ? $this->redis->set($prefixed, $payload, 'EX', $ttl)
                : $this->redis->set($prefixed, $payload);
        }

        return $this->statusIsOk($status);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $key): bool
    {
        $prefix = $this->getPrefix();

        if (false === strpos($key, $prefix)) {
            $key = $prefix . $key;
        }

        $this->ensurePhpredisConnected();

        if (self::DRIVER_PHPREDIS === $this->driver) {
            return $this->redis->del($key) > 0;
        }

        return $this->redis->del([$key]) > 0;
    }

    /**
     * {@inheritDoc}
     */
    public function keys(): array
    {
        $this->ensurePhpredisConnected();

        $keys = $this->redis->keys($this->getPrefix() . '*');

        return \is_array($keys) ? $keys : [];
    }

    /**
     * Choose phpredis when the extension is loaded, otherwise Predis.
     *
     * @return string
     */
    protected function detectDriver(): string
    {
        if (\extension_loaded('redis') && \class_exists(\Redis::class, false)) {
            return self::DRIVER_PHPREDIS;
        }

        if (\class_exists(\Predis\Client::class)) {
            return self::DRIVER_PREDIS;
        }

        throw new RuntimeException('RedisStore requires the phpredis extension or predis/predis.');
    }

    /**
     * Open a Redis connection for the selected driver.
     *
     * @param array $options
     *
     * @return \Redis|\Predis\Client
     */
    protected function connect(array $options)
    {
        if (self::DRIVER_PHPREDIS === $this->driver) {
            if ( ! \extension_loaded('redis') || ! \class_exists(\Redis::class, false)) {
                throw new RuntimeException('The phpredis extension is not available.');
            }

            return new \Redis();
        }

        if (self::DRIVER_PREDIS === $this->driver) {
            if ( ! \class_exists(\Predis\Client::class)) {
                throw new RuntimeException('predis/predis is not available.');
            }

            return new \Predis\Client($options);
        }

        throw new RuntimeException('Unknown RedisStore driver: ' . $this->driver);
    }

    /**
     * Connect phpredis on first use so construction stays lazy like Predis.
     *
     * @return void
     */
    protected function ensurePhpredisConnected(): void
    {
        if (self::DRIVER_PHPREDIS !== $this->driver || $this->phpredisConnected) {
            return;
        }

        $options = $this->options;
        $host = $options['host'] ?? '127.0.0.1';
        $port = (int) ($options['port'] ?? 6379);
        $timeout = isset($options['timeout']) ? (float) $options['timeout'] : 0.0;
        $database = (int) ($options['database'] ?? 0);

        try {
            $connected = $this->redis->connect($host, $port, $timeout);
        } catch (\RedisException $e) {
            throw new RuntimeException('Unable to connect to Redis at ' . $host . ':' . $port . '.', 0, $e);
        }

        if (true !== $connected) {
            throw new RuntimeException('Unable to connect to Redis at ' . $host . ':' . $port . '.');
        }

        if ( ! empty($options['password'])) {
            try {
                $authed = $this->redis->auth($options['password']);
            } catch (\RedisException $e) {
                throw new RuntimeException('Redis authentication failed.', 0, $e);
            }

            if (true !== $authed) {
                throw new RuntimeException('Redis authentication failed.');
            }
        }

        if (0 !== $database) {
            try {
                $selected = $this->redis->select($database);
            } catch (\RedisException $e) {
                throw new RuntimeException('Unable to select Redis database ' . $database . '.', 0, $e);
            }

            if (true !== $selected) {
                throw new RuntimeException('Unable to select Redis database ' . $database . '.');
            }
        }

        $this->phpredisConnected = true;
    }

    /**
     * Normalize SET responses from phpredis and Predis.
     *
     * @param mixed $status
     *
     * @return bool
     */
    protected function statusIsOk($status): bool
    {
        if (\is_object($status) && \method_exists($status, 'getPayload')) {
            return 'OK' === $status->getPayload();
        }

        return true === $status || 'OK' === $status;
    }
}
