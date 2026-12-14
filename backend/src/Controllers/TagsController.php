<?php

namespace NewSolari\Tags\Controllers;

use NewSolari\Core\Http\BaseController;
use NewSolari\Core\Http\Traits\MiniAppControllerTrait;
use NewSolari\Tags\Models\Tag;
use NewSolari\Tags\Requests\StoreTagRequest;
use NewSolari\Tags\Requests\UpdateTagRequest;
use NewSolari\Tags\TagsPlugin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TagsController extends BaseController
{
    use MiniAppControllerTrait;

    /**
     * The Tags plugin instance.
     *
     * @var TagsPlugin|null
     */
    protected $tagsPlugin;

    /**
     * Get the Tags plugin instance.
     */
    protected function getTagsPlugin(): TagsPlugin
    {
        if (! $this->tagsPlugin) {
            $this->tagsPlugin = new TagsPlugin;
        }

        return $this->tagsPlugin;
    }

    /** @return list<string> */
    protected function getRelations(): array
    {
        return [];
    }

    public function index(Request $request): JsonResponse
    {
        return $this->indexWithPlugin(
            $request,
            $this->getTagsPlugin(),
            'getTagsQuery',
            'read'
        );
    }

    public function store(StoreTagRequest $request): JsonResponse
    {
        return $this->storeWithPlugin(
            $request,
            $this->getTagsPlugin(),
            'createTagWithRelations',
            'create'
        );
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->showWithPlugin(
            $request,
            $id,
            $this->getTagsPlugin(),
            'read'
        );
    }

    public function update(UpdateTagRequest $request, string $id): JsonResponse
    {
        return $this->systemTagDenied($request, $id, 'update') ?? $this->updateWithPlugin(
            $request,
            $id,
            $this->getTagsPlugin(),
            'updateDataItem',
            'update'
        );
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        return $this->systemTagDenied($request, $id, 'delete') ?? $this->destroyWithPlugin(
            $request,
            $id,
            $this->getTagsPlugin(),
            'delete'
        );
    }

    /**
     * 403 when the caller may otherwise change or delete this tag but it is a system tag and they
     * are not a system user (TagsPlugin::systemTagRefusal()). The plugin refuses that too, by
     * throwing an AuthorizationException, which updateWithPlugin()/destroyWithPlugin() let through
     * to the exception renderer: also a 403 with the same text, but in the renderer's body (with a
     * `message` key); this answers first, in the controller's own errorResponse() shape. Null in
     * every other case, also for a missing tag or one they may not change at all: the trait answers
     * those (404, 403) as for any tag, without saying it is a system tag.
     */
    protected function systemTagDenied(Request $request, string $id, string $action): ?JsonResponse
    {
        $tag = Tag::find($id);
        if (! $tag instanceof Tag) {
            return null;
        }
        $user = $this->getAuthenticatedUser($request);
        $plugin = $this->getTagsPlugin();
        if (! $plugin->checkDataAccess($tag, $user, $action)) {
            return null;
        }
        $refusal = $plugin->systemTagRefusal($tag, $user);

        return $refusal === null ? null : $this->errorResponse($refusal, 403);
    }

    public function search(Request $request): JsonResponse
    {
        return $this->searchWithPlugin(
            $request,
            $this->getTagsPlugin(),
            'getTagsQuery',
            'read'
        );
    }

    public function export(Request $request): JsonResponse
    {
        return $this->exportWithPlugin(
            $request,
            $this->getTagsPlugin(),
            'exportTags',
            'export'
        );
    }

    public function statistics(Request $request): JsonResponse
    {
        return $this->statisticsWithPlugin(
            $request,
            $this->getTagsPlugin(),
            'read'
        );
    }
}
