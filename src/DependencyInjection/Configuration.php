<?php

namespace Norvutec\CronManagerBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

class Configuration implements ConfigurationInterface
{
    public const DEFAULT_RUN_LOCK_TTL = 300.0;
    public const DEFAULT_MAX_OUTPUT_BYTES = 65536;

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('norvutec_cron_manager');
        $rootNode = $treeBuilder->getRootNode();

        $rootNode
            ->children()
                ->floatNode('run_lock_ttl')
                    ->info('TTL in seconds for cronmanager:job:<tag> locks. Should exceed each job\'s process timeout (default 60s via #[Cronjob] timeout, or longer if configured). On crash the lock expires after this TTL.')
                    ->defaultValue(self::DEFAULT_RUN_LOCK_TTL)
                    ->min(1.0)
                ->end()
                ->integerNode('max_output_bytes')
                    ->info('Maximum UTF-8-safe byte size per stream (output and error) persisted in cronjob_history. Excess bytes are truncated with a notice. Default is 65536 (64 KiB).')
                    ->defaultValue(self::DEFAULT_MAX_OUTPUT_BYTES)
                    ->min(0)
                ->end()
            ->end()
        ;

        return $treeBuilder;
    }
}
