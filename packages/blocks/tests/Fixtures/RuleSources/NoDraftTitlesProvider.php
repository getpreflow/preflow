<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\RuleSources;

use Preflow\Blocks\BlockDefinition;
use Preflow\Blocks\BlockRuleSources;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Validation\Message;
use Preflow\Validation\ValidationContext;
use Preflow\Validation\ValidationRule;

/**
 * A package's provider, listed before BlocksServiceProvider: it binds BlockRuleSources when it is
 * not bound yet and adds a rule refusing the title "Draft" of a section block, in register().
 */
final class NoDraftTitlesProvider extends ServiceProvider
{
    public function register(Container $container): void
    {
        if (!$container->bound(BlockRuleSources::class)) {
            $container->instance(BlockRuleSources::class, new BlockRuleSources());
        }
        $container->get(BlockRuleSources::class)->add(static function (TypeFieldDefinition $field, BlockDefinition $block): array {
            if ($block->key !== 'section' || $field->name !== 'title') {
                return [];
            }

            return [new class implements ValidationRule {
                public function validate(mixed $value, ValidationContext $context): true|Message
                {
                    return $value === 'Draft' ? new Message('fixture.no_draft', [], null, 'A section is not titled "Draft".') : true;
                }
            }];
        });
    }
}
