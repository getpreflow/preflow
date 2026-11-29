<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Fixtures\RuleSources;

use Preflow\Blocks\BlockDefinition;
use Preflow\Blocks\BlockRuleSources;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Validation\Message;
use Preflow\Validation\ValidationContext;
use Preflow\Validation\ValidationRule;

/**
 * A package's provider listed after Folio, adding a block field rule in boot(): after Folio
 * built the block value checks for its own field rules. It refuses a link block's address
 * "javascript:" in Folio's form as on every write.
 */
final class LateRuleProvider extends ServiceProvider
{
    public function register(Container $container): void {}

    public function boot(Container $container): void
    {
        $container->get(BlockRuleSources::class)->add(static function (TypeFieldDefinition $field, BlockDefinition $block): array {
            if ($block->key !== 'link' || $field->name !== 'url') {
                return [];
            }

            return [new class implements ValidationRule {
                public function validate(mixed $value, ValidationContext $context): true|Message
                {
                    return is_string($value) && str_starts_with($value, 'javascript:')
                        ? new Message('fixture.no_script', [], null, 'A link leads to a page, not to a script.')
                        : true;
                }
            }];
        });
    }
}
