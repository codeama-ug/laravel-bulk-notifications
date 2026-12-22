<?php

namespace Codeama\BulkNotifications\Benchmarks\Support;

use PhpBench\DependencyInjection\Container;
use PhpBench\DependencyInjection\ExtensionInterface;
use PhpBench\Executor\CompositeExecutor;
use PhpBench\Executor\Method\ErrorHandlingExecutorDecorator;
use PhpBench\Executor\Method\RemoteMethodExecutor;
use PhpBench\Extension\RunnerExtension;
use PhpBench\Remote\Launcher;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Registers the query_count executor. Enabled in phpbench.json under core.extensions.
 */
class QueryCountExtension implements ExtensionInterface
{
    public function load(Container $container): void
    {
        $container->register(QueryCountExecutor::class, fn (Container $container): CompositeExecutor => new CompositeExecutor(
            new QueryCountExecutor($container->get(Launcher::class)),
            new ErrorHandlingExecutorDecorator($container->get(RemoteMethodExecutor::class)),
        ), [RunnerExtension::TAG_EXECUTOR => ['name' => 'query_count']]);
    }

    public function configure(OptionsResolver $resolver): void {}
}
