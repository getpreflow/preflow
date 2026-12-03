<?php

declare(strict_types=1);

namespace Preflow\DevTools\Command;

use Preflow\Core\Application;

/**
 * richtext:blank-starts, the name of richtext:check in 0.102.1. Since 0.102.2 it runs
 * RichTextCheckCommand (which lists more than blank starts: trailing empty lines and <div>
 * paragraphs too, and takes --fix) and says on stderr that the name changed.
 *
 * @since 0.102.1
 * @deprecated since 0.102.2, removed in 0.103: use richtext:check (RichTextCheckCommand).
 */
final class RichTextBlankStartsCommand implements CommandInterface
{
    /**
     * @param (\Closure(): Application)|null $appFactory returns a booted application (tests)
     * @param resource|null $stderr where a failure is written (default STDERR)
     */
    public function __construct(
        private readonly ?\Closure $appFactory = null,
        private readonly mixed $stderr = null,
    ) {}

    public function getName(): string { return RichTextCheckCommand::OLD_NAME; }

    public function getDescription(): string { return 'Old name of richtext:check (goes in 0.103)'; }

    public function execute(array $args): int
    {
        return (new RichTextCheckCommand($this->appFactory, $this->stderr, RichTextCheckCommand::OLD_NAME))->execute($args);
    }
}
