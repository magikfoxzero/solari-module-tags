<?php

namespace NewSolari\Tags;

use NewSolari\Core\Module\Contracts\ModuleInterface;

class TagsModule implements ModuleInterface
{
    public function getId(): string { return 'tags'; }
    public function getName(): string { return 'Tags'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getType(): string { return 'mini-app'; }

    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}

    /** @return array<string, string> module id => version constraint */
    public function getDependencies(): array { return ['core' => '>=1.0.0']; }
    /** @return array<string, string> module id => version constraint */
    public function getOptionalDependencies(): array { return []; }
    public function getServiceContract(): ?string { return null; }

    /**
     * The "frontend" block of module.json (decoded JSON), or null when there is none.
     *
     * @return array<mixed>|null
     */
    public function getFrontendManifest(): ?array
    {
        $json = file_get_contents(__DIR__ . '/../module.json');
        if ($json === false) {
            return null;
        }
        $manifest = json_decode($json, true);
        $frontend = is_array($manifest) ? ($manifest['frontend'] ?? null) : null;

        return is_array($frontend) ? $frontend : null;
    }
}
