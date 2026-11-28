<?php

namespace Tests\Unit;

use App\Jobs\LaunchServerNodeJob;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

class LaunchServerNodeJobDeployCommandsTest extends TestCase
{
    /**
     * @return array<int, string>
     */
    private function commands(): array
    {
        $method = new ReflectionMethod(LaunchServerNodeJob::class, 'nodeDeployCommands');
        $method->setAccessible(true);

        return (array) $method->invoke(new LaunchServerNodeJob(1));
    }

    /**
     * Node sizes its default heap from system RAM — about 512 MB on a 1 GB
     * node, below what this app's entry points need. The build then dies with
     * "JavaScript heap out of memory" while the OS still has free memory and
     * swap, so it never reaches the OOM killer and leaves nothing in dmesg.
     * deploy.sh has carried the same guard for the admin node all along.
     */
    #[Test]
    public function the_vite_build_raises_the_v8_heap_limit(): void
    {
        $build = array_values(array_filter(
            $this->commands(),
            static fn (string $command): bool => str_contains($command, 'npm run build')
        ));

        $this->assertCount(1, $build, 'Expected exactly one vite build command.');
        // The prefix has to sit immediately before `npm run build` so it is
        // exported into the build process, matching deploy.sh.
        $this->assertMatchesRegularExpression('/NODE_OPTIONS=--max-old-space-size=\d+ npm run build/', $build[0]);
    }

    #[Test]
    public function the_deploy_installs_dependencies_before_building(): void
    {
        $commands = $this->commands();

        $composer = $this->indexOfCommandContaining($commands, 'composer install');
        $npmCi = $this->indexOfCommandContaining($commands, 'npm ci');
        $build = $this->indexOfCommandContaining($commands, 'npm run build');
        $migrate = $this->indexOfCommandContaining($commands, 'artisan migrate');

        $this->assertLessThan($build, $npmCi, 'npm ci must run before the build.');
        $this->assertLessThan($migrate, $composer, 'composer install must run before migrations.');
    }

    /**
     * NodePanel checks the new code out in place, so it serves requests for
     * the whole build. Migrating after the build ran that code on the old
     * schema for minutes on every deploy, and for good whenever the build
     * died. deploy.sh migrates before its asset step for the same reason.
     */
    #[Test]
    public function the_deploy_migrates_before_building(): void
    {
        $commands = $this->commands();
        $npmCi = $this->indexOfCommandContaining($commands, 'npm ci');

        $this->assertLessThan($npmCi, $this->indexOfCommandContaining($commands, 'artisan migrate'));
        $this->assertLessThan($npmCi, $this->indexOfCommandContaining($commands, 'artisan tenant:migrate'));
    }

    /**
     * deploy.sh is the reference for how a node is built, and the admin node
     * still deploys with it, so the launcher's list must not drift from it.
     * deploy.sh cannot be the deploy command itself: it runs its own git pull
     * and NodePanel's deploy-command environment has no deploy key.
     */
    #[Test]
    public function the_commands_cover_every_step_deploy_sh_performs(): void
    {
        $commands = implode("\n", $this->commands());

        foreach ([
            'composer install',
            'npm ci',
            'npm run build',
            'public/build.new/manifest.json',  // aborts without a manifest
            'storage:link',
            'migrate --force',
            // The node's own database is only half of it: a gym on its own
            // database keeps the schema it was provisioned with unless the
            // deploy migrates it too.
            'tenant:migrate',
            'optimize:clear',
            'view:clear',
            'queue:restart',
            'schedule:run',                // scheduler cron
        ] as $step) {
            $this->assertStringContainsString($step, $commands, "Deploy commands lost deploy.sh's '{$step}' step.");
        }
    }

    #[Test]
    public function the_scheduler_cron_replaces_rather_than_stacks_entries(): void
    {
        $cron = $this->commandContaining('schedule:run');

        // Re-deploying must not append a second identical crontab line.
        $this->assertStringContainsString('grep -Fv "artisan schedule:run"', $cron);
        $this->assertStringContainsString('| crontab -', $cron);
    }

    #[Test]
    public function the_deploy_restarts_queue_workers_before_installing_cron(): void
    {
        $commands = $this->commands();

        // Workers hold old code in memory until they cycle.
        $this->assertGreaterThan(
            $this->indexOfCommandContaining($commands, 'optimize:clear'),
            $this->indexOfCommandContaining($commands, 'queue:restart'),
        );
    }

    private function commandContaining(string $needle): string
    {
        $commands = $this->commands();

        return (string) $commands[$this->indexOfCommandContaining($commands, $needle)];
    }

    /**
     * @param array<int, string> $commands
     */
    private function indexOfCommandContaining(array $commands, string $needle): int
    {
        foreach ($commands as $index => $command) {
            if (str_contains($command, $needle)) {
                return $index;
            }
        }

        $this->fail("No deploy command contains '{$needle}'.");
    }

    #[Test]
    public function the_build_never_deletes_the_assets_the_node_is_serving(): void
    {
        $commands = implode("
", $this->commands());

        // NodePanel used to run `rm -rf public/build && npm run build`, which
        // took every site on the node down for the length of the build and
        // left them down for good if it failed. Three outages came from it.
        $this->assertStringNotContainsString('rm -rf public/build &&', $commands);
        $this->assertStringContainsString('--outDir public/build.new', $commands);

        // The swap is two renames, so public/build is never absent.
        $this->assertStringContainsString('mv public/build.new public/build', $commands);

        $build = $this->indexOfCommandContaining($this->commands(), 'npm run build');
        $swap = $this->indexOfCommandContaining($this->commands(), 'mv public/build.new public/build');
        $this->assertLessThan($swap, $build, 'The swap must come after the build.');
    }
}
