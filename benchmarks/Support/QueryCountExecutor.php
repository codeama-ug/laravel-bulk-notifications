<?php

namespace Codeama\BulkNotifications\Benchmarks\Support;

use PhpBench\Executor\Benchmark\TemplateExecutor;
use PhpBench\Executor\Exception\ExecutionError;
use PhpBench\Executor\ExecutionContext;
use PhpBench\Executor\ExecutionResults;
use PhpBench\Model\Result\MemoryResult;
use PhpBench\Model\Result\TimeResult;
use PhpBench\Registry\Config;
use PhpBench\Remote\Exception\ScriptErrorException;
use PhpBench\Remote\Launcher;
use RuntimeException;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * PHPBench's remote executor, plus a {@see QueryCountResult} for benchmarks implementing {@see CountsQueries}.
 *
 * Runs every iteration in its own process, like the default executor, with a copy of its template that also
 * reports the query count (query-count.template).
 */
class QueryCountExecutor extends TemplateExecutor
{
    public function __construct(private readonly Launcher $launcher)
    {
        parent::__construct($launcher, __DIR__.'/query-count.template');
    }

    public function configure(OptionsResolver $options): void
    {
        parent::configure($options);
        $options->setDefaults([self::OPTION_SAFE_PARAMETERS => true]);
    }

    /**
     * Same as TemplateExecutor::execute(), which drops everything from the script but time and memory.
     */
    public function execute(ExecutionContext $context, Config $config): ExecutionResults
    {
        $payload = $this->launcher->payload(__DIR__.'/query-count.template', $this->createTokens($context, $config), $context->getTimeout());
        $payload->mergePhpConfig(['max_execution_time' => 0, ...$config[self::OPTION_PHP_CONFIG] ?? []]);

        try {
            $result = $payload->launch();
        } catch (ScriptErrorException $error) {
            throw new ExecutionError(sprintf(
                "Benchmarking script exited with code %s\n\n%s",
                $error->getExitCode() ?? 'unknown',
                $error->getMessage(),
            ));
        }

        if (! empty($result['buffer'])) {
            throw new RuntimeException(sprintf('Benchmark made some noise: %s', $result['buffer']));
        }

        $results = ExecutionResults::fromResults(
            TimeResult::fromArray($result['time']),
            MemoryResult::fromArray($result['mem']),
        );

        if (isset($result['queries'])) {
            $results->add(QueryCountResult::fromArray($result['queries']));
        }

        return $results;
    }
}
