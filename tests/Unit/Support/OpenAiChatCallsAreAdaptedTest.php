<?php

namespace Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Guard: every OpenAI chat call in app/ must pass its payload through
 * OpenAiChatParams::adapt(), so newer models never receive the unsupported
 * `max_tokens` / `temperature` parameters.
 */
class OpenAiChatCallsAreAdaptedTest extends TestCase
{
    public function test_every_chat_call_wraps_its_payload_with_adapter(): void
    {
        $offenders = [];
        $found = 0;
        $root = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'app';

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            if (preg_match_all('/chat\(\)\s*->\s*(create|createStreamed)\(\s*([^\s]{0,30})/', $source, $matches, PREG_SET_ORDER) === 0) {
                continue;
            }

            foreach ($matches as $match) {
                $found++;
                if (! str_starts_with($match[2], 'OpenAiChatParams::adapt(')) {
                    $offenders[] = $file->getPathname().' -> '.$match[0];
                }
            }
        }

        $this->assertGreaterThan(0, $found, 'Guard found no OpenAI chat calls; the pattern is stale.');
        $this->assertSame([], $offenders, "OpenAI chat calls must use OpenAiChatParams::adapt():\n".implode("\n", $offenders));
    }
}
