<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * REQ-03 (security audit C-09, C-10, C-14): what the deployment files promise, read in the files themselves.
 * The image is built and started by the `docker` job of the CI; these checks cost nothing and run everywhere.
 */
class DeploymentFilesTest extends TestCase
{
    private function file(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/'.$name);
    }

    public function test_both_services_of_the_production_stack_bound_their_logs(): void
    {
        $compose = $this->file('compose.production.yaml');

        foreach (['app', 'db'] as $service) {
            // The block of a service: its name two spaces in, then every line further in (or empty).
            $this->assertSame(1, preg_match('/^  '.$service.":\n((?:(?:    .*)?\n)+)/m", $compose, $block), "Service {$service}.");
            $this->assertStringContainsString(
                "    logging:\n      driver: json-file\n      options:\n        max-size: \"10m\"\n        max-file: \"5\"\n",
                $block[1],
                "The logs of {$service} are kept in at most five files of ten megabytes.",
            );
        }
    }

    public function test_the_image_leaves_out_what_a_trial_on_the_machine_may_have_left(): void
    {
        $ignored = explode("\n", trim($this->file('.dockerignore')));

        // Files sent during a local import, a cached configuration (it holds the secrets of the machine), test results.
        foreach (['storage/app/private/*', 'storage/app/public/*', 'bootstrap/cache/*', '.phpunit.result.cache'] as $entry) {
            $this->assertContains($entry, $ignored);
        }
        // What the application reads at run time is not left out.
        foreach (['VERSION', 'public', 'config', 'storage'] as $needed) {
            $this->assertNotContains($needed, $ignored);
        }
    }

    public function test_search_engines_are_asked_to_index_nothing(): void
    {
        $this->assertSame("User-agent: *\nDisallow: /\n", $this->file('public/robots.txt'));
    }
}
