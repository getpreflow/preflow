<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Video;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\Fields\EmbedProviders;
use Preflow\Fields\Values\Embed;
use Preflow\I18n\Translator;
use Preflow\Validation\Blank;
use Preflow\View\AssetCollector;

/**
 * The video block: a video of YouTube or Vimeo (or a host the site added to EmbedProviders) in a
 * <figure>, drawn by preflow/fields' embed_player(): the bound EmbedPlayer, the privacy player by
 * default, which loads nothing from the video's host before the visitor starts it (the player's
 * own script and rules come with it, from preflow/fields). The editor's caption shows in a
 * <figcaption> when given.
 *
 * The template gets video (the stored video, read as Embed::fromStored() reads it; null when there
 * is none or its address is no video of a known host, and then the block renders nothing), caption
 * (trimmed, '' when not given) and title (the player's name: the caption, else the block's label
 * "Video" in the page's language), printed as embed_player(video, title).
 *
 * @since 0.95.0
 */
#[Block(key: 'video', label: 'block-library.video.label', group: 'block-library.groups.media', icon: 'video', description: 'block-library.video.description')]
final class Video extends BlockComponent
{
    /** @var mixed the stored video: {provider, id, url, poster}, JSON text of it, or a plain address; null when there is none */
    #[BlockField(type: 'embed', label: 'block-library.video.fields.video.label', help: 'block-library.video.fields.video.help', validate: ['required'])]
    public mixed $video = null;

    #[BlockField(type: 'string', label: 'block-library.video.fields.caption.label', translatable: true)]
    public string $caption = '';

    public string $title = '';

    public function __construct(
        private readonly AssetCollector $assets,
        private readonly EmbedProviders $providers,
        private readonly Translator $translator,
    ) {}

    public function resolveState(): void
    {
        $this->video = Embed::fromStored($this->video, $this->providers)?->toStored();
        $this->caption = Blank::text($this->caption) ? '' : trim($this->caption);
        $this->title = $this->caption !== '' ? $this->caption : $this->translator->get('block-library.video.label');

        BlockStyles::add($this->assets, __DIR__ . '/Video.css', 'pf-video');
    }
}
