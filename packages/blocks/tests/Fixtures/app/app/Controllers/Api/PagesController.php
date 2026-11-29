<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use Preflow\Blocks\Layouts\LayoutInput;
use Preflow\Core\Exceptions\NotFoundHttpException;
use Preflow\Core\Http\Json;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Records\RecordOutput;
use Preflow\Routing\Attributes\Get;
use Preflow\Routing\Attributes\Patch;
use Preflow\Routing\Attributes\Route;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Pages as JSON, written the way a site writes its API: its own fields by name, the layout and
 * areas through the core under the system keys "_layout" and "_areas" (RecordOutput to read,
 * LayoutInput to merge a body), so a field of the page's own named "layout" sits beside them; the save through
 * DataManager::saveType(), so a refusal is the core's (422 with "errors", as Folio's form refuses).
 * An areas field of the page (0.92) is read through RecordOutput (its value, AreasFieldValue) and
 * merged with LayoutInput::mergeField().
 * A real site adds its authentication (TokenAuthMiddleware) to the write.
 */
#[Route('/api/pages')]
final class PagesController
{
    /** The page's own fields this API reads and writes, where its type has them. */
    private const array FIELDS = ['title', 'slug', 'layout', 'areas'];

    public function __construct(
        private readonly DataManager $data,
        private readonly RecordOutput $output,
        private readonly LayoutInput $input,
    ) {}

    #[Get('/{id}')]
    public function show(ServerRequestInterface $request): ResponseInterface
    {
        return Json::data($this->present($this->page($request)));
    }

    #[Patch('/{id}')]
    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $page = $this->page($request);
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        $values = $page->toArray();
        foreach ($this->fields($page) as $field) {
            if (array_key_exists($field, $body)) {
                $values[$field] = $body[$field];
            }
        }
        // "_layout" and "_areas" of the body, merged under the core's rules (refusals are 422).
        $values = $this->input->merge($page->getType(), $values, $body);
        // Its areas fields (a layout from a named set and its areas), by the same rules.
        foreach ($this->areasFields($page) as $name => $field) {
            if (array_key_exists($name, $body)) {
                $values[$name] = $this->input->mergeField($field, $values[$name] ?? null, $body[$name]);
            }
        }
        $this->data->saveType(DynamicRecord::fromArray($page->getType(), $values));

        return Json::data($this->present($this->data->findIn($page->getType(), (string) $page->getId()) ?? $page));
    }

    private function page(ServerRequestInterface $request): DynamicRecord
    {
        return $this->data->findType('page', (string) $request->getAttribute('id'))
            ?? throw new NotFoundHttpException('Page not found.');
    }

    /** @return array<string, mixed> */
    private function present(DynamicRecord $page): array
    {
        $data = ['id' => $page->getId()];
        foreach ($this->fields($page) as $field) {
            $data[$field] = $page->get($field);
        }
        // The areas fields and "_layout", "_areas", "_unplaced" as the core reads them out.
        $read = $this->output->toArray($page);
        foreach (array_keys($this->areasFields($page)) as $name) {
            $data[$name] = $read[$name] ?? null;
        }
        foreach (['_layout', '_areas', '_unplaced'] as $key) {
            if (array_key_exists($key, $read)) {
                $data[$key] = $read[$key];
            }
        }

        return $data;
    }

    /**
     * @return list<string> the FIELDS the page's type has, but not its areas fields: their body value
     *         goes through mergeField(), which keeps the stored columns the body does not name
     */
    private function fields(DynamicRecord $page): array
    {
        $areas = $this->areasFields($page);

        return array_values(array_filter(self::FIELDS, static fn (string $field): bool => isset($page->getType()->fields[$field]) && !isset($areas[$field])));
    }

    /** @return array<string, \Preflow\Data\TypeFieldDefinition> the page's fields of the type "areas" */
    private function areasFields(DynamicRecord $page): array
    {
        return array_filter($page->getType()->fields, static fn ($field): bool => $field->type === 'areas');
    }
}
