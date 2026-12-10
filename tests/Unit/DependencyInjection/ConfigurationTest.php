<?php

declare(strict_types=1);

namespace Norvutec\CronManagerBundle\Tests\Unit\DependencyInjection;

use Norvutec\CronManagerBundle\DependencyInjection\Configuration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

final class ConfigurationTest extends TestCase
{
    public function testDefaults(): void
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), []);

        self::assertSame(300.0, $config['run_lock_ttl']);
        self::assertSame(65536, $config['max_output_bytes']);
    }

    public function testCustomMaxOutputBytes(): void
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [
            ['max_output_bytes' => 131072],
        ]);

        self::assertSame(131072, $config['max_output_bytes']);
    }

    public function testZeroMaxOutputBytesIsAllowed(): void
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [
            ['max_output_bytes' => 0],
        ]);

        self::assertSame(0, $config['max_output_bytes']);
    }

    public function testNegativeMaxOutputBytesIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $processor = new Processor();
        $processor->processConfiguration(new Configuration(), [
            ['max_output_bytes' => -1],
        ]);
    }
}
