<?php
declare(strict_types=1);

namespace Ktits\Services\Sync;

use RuntimeException;

final class AdapterFactory
{
    private $factory;

    public function __construct(?callable $factory = null)
    {
        $this->factory = $factory;
    }

    public function create(array $source): SourceAdapterInterface
    {
        if ($this->factory !== null) {
            $adapter = ($this->factory)($source);
            if (!$adapter instanceof SourceAdapterInterface) {
                throw new RuntimeException('Фабрика не вернула SourceAdapterInterface.');
            }
            return $adapter;
        }

        $platform = strtolower(trim((string)($source['platform'] ?? '')));
        if ($platform === 'telegram') {
            return new TelegramSourceAdapter($source);
        }
        if ($platform === 'max') {
            return new MaxSourceAdapter($source);
        }
        throw new RuntimeException('Неподдерживаемая платформа синхронизации: ' . $platform . '.');
    }
}
