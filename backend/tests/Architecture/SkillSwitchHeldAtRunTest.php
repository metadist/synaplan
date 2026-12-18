<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * A step behind a switch asks the switch when it runs, not only when the
 * planner is told about it.
 *
 * A runner names its switch in its descriptor (`enabledFlag:`), and the
 * skill catalog then hides the step from the planner while the switch is
 * off. A Saved Task with its own steps, a resumed run and a plan made
 * before the switch went off do not pass the planner, so the runner itself
 * must refuse. This scan holds every file that names a switch in a
 * descriptor to asking that same switch inside `run()`.
 *
 * It reads `enabledFlag: MultitaskRoutingConfig::<KEY>` as every descriptor
 * writes it today, and the bodies of `run()` and of the methods `run()`
 * calls on `$this` (as ResearchRunner asks in `start()`), each up to its
 * closing brace at method indentation. A check elsewhere in the file, such
 * as in a plan adjuster, does not count.
 */
final class SkillSwitchHeldAtRunTest extends TestCase
{
    public function testEveryRunnerAsksTheSwitchItIsHiddenBy(): void
    {
        $root = dirname(__DIR__, 2).'/src';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $named = 0;
        $missing = [];
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (preg_match_all('/enabledFlag:\s*MultitaskRoutingConfig::(\w+)/', $code, $matches) < 1) {
                continue;
            }
            $run = self::runAndItsHelpers($code);
            foreach (array_unique($matches[1]) as $flag) {
                ++$named;
                if (1 !== preg_match('/isFeatureEnabled\(\s*MultitaskRoutingConfig::'.$flag.'\b/', $run)) {
                    $missing[] = substr($file->getPathname(), strlen($root) + 1).' => '.$flag;
                }
            }
        }
        sort($missing);

        self::assertGreaterThan(0, $named, 'The scan found no runner that names a switch; the pattern no longer matches the descriptors.');
        self::assertSame([], $missing, 'These runners are hidden by a switch but do not ask it when they run. Ask MultitaskRoutingConfig::isFeatureEnabled() at the top of run().');
    }

    /** The body of `run()` and of every method of the class it calls on `$this`. */
    private static function runAndItsHelpers(string $code): string
    {
        $run = self::body($code, 'public function run(');
        $bodies = [$run];
        if (preg_match_all('/\$this->(\w+)\(/', $run, $calls) > 0) {
            foreach (array_unique($calls[1]) as $method) {
                $bodies[] = self::body($code, 'function '.$method.'(');
            }
        }

        return implode("\n", $bodies);
    }

    /** A method's body from its signature to its closing brace, or '' when the file has none. */
    private static function body(string $code, string $signature): string
    {
        $start = strpos($code, $signature);
        if (false === $start) {
            return '';
        }
        $end = strpos($code, "\n    }\n", $start);

        return substr($code, $start, false === $end ? null : $end - $start);
    }
}
