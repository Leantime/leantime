<?php

namespace Leantime\Domain\Plugins\Models;

use Illuminate\Support\Str;
use Leantime\Domain\Plugins\Contracts\PluginDisplayStrategy;

class InstalledPlugin implements PluginDisplayStrategy
{
    public ?int $id;

    public string $name;

    public bool $enabled;

    public string $description;

    public string $version;

    public string $imageUrl = '';

    public string $vendorDisplayName;

    public int $vendorId;

    public string $vendorEmail;

    public string $installdate;

    public string $foldername;

    public string $homepage;

    public string|array $authors;

    public ?string $format;

    public ?string $license;

    public ?string $type;

    public ?bool $installed;

    public ?string $startingPrice;

    public ?string $calculatedMonthlyPrice;

    public ?string $identifier;

    /** The Leantime versions this plugin supports (Composer constraint), from its composer.json. */
    public ?string $requires = null;

    /** Whether the running Leantime version is in {@see $requires}; null until it has been checked. */
    public ?bool $compatible = null;

    /** The Leantime version this plugin needs at least, when this one is older; null otherwise. */
    public ?string $needsLeantime = null;

    /** A newer marketplace version that supports this Leantime version, from the last update check. */
    public ?string $availableUpdate = null;

    /** A newer marketplace version the license key doesn't get because its updates plan ended, from the last update check. */
    public ?string $renewalUpdate = null;

    /** The day (Y-m-d) the updates plan stopped covering new releases, when {@see $renewalUpdate} is set. */
    public ?string $updatesEndedOn = null;

    /** Where the updates plan is renewed (marketplace account), when {@see $renewalUpdate} is set. */
    public ?string $renewUrl = null;

    /**
     * Where the plugin is in Leantime: the words of the path ("My Work", "Notes"), and its address
     * when there is one address for it (a page inside every project has none). Null when it has no
     * page of its own, or is off.
     *
     * @var array{path: array<int, string>, url: string|null}|null
     */
    public ?array $place = null;

    /** What turning it on changes for other people; null when there is nothing to say, or it is on. */
    public ?string $turnOnNote = null;

    /**
     * Installed in this session and not turned on since: the marketplace identifier it was installed with,
     * or empty for a folder someone copied in. Null for every other plugin.
     */
    public ?string $installedAs = null;

    /** Whether its files are gone from this server, so it isn't running; null until it has been checked. */
    public ?bool $filesMissing = null;

    /**
     * The last characters of the saved license key, so people can tell which one it is. Null when
     * there is none, or it is too short to show a part of it.
     */
    public function licenseKeyEnding(): ?string
    {
        $license = trim((string) ($this->license ?? ''));

        return strlen($license) >= 12 ? substr($license, -4) : null;
    }

    public function getCardDesc(): string
    {
        return $this->description ??= '';
    }

    /**
     * Retrieves the metadata links for the plugin.
     *
     * The metadata links include author's email, author's name, plugin version, and homepage URL.
     * If the authors are not empty, the email of the first author is included as a link.
     * If the version is not empty, the plugin version is included as a link.
     * If the homepage is not empty, the homepage URL is included as a link.
     *
     * @return array An array of metadata links.
     */
    public function getMetadataLinks(): array
    {
        $links = [];

        if (! empty($this->vendorDisplayName) && (! empty($this->vendorId) || ! empty($this->vendorEmail))) {
            $vendor = [
                'prefix' => __('text.by'),
                'display' => $this->vendorDisplayName,
            ];

            $vendor['link'] = ! empty($this->vendorId) ? BASE_URL.'/plugins/marketplace?'.http_build_query(['vendor_id' => $this->vendorId]) : "mailto:{$this->vendorEmail}";

            $links[] = $vendor;
        }

        if (! empty($this->authors) && is_array($this->authors)) {
            $author = $this->authors[0];

            if (is_object($author)) {
                $links[] = [
                    'prefix' => __('text.by'),
                    'link' => "mailto:{$author->email}",
                    'text' => $author->name,
                ];
            }
        }

        if (! empty($this->version)) {
            $links[] = [
                'prefix' => __('text.version'),
                'text' => $this->version,
            ];
        }

        if (! empty($this->homepage)) {
            $links[] = [
                'link' => $this->homepage,
                'text' => __('text.visit_site'),
            ];
        }

        return $links;
    }

    /**
     * The picture in the plugin's own folder, as a data URL; null when it has none.
     */
    public function ownPicture(): ?string
    {
        if (! file_exists($image = APP_ROOT.'/app/Plugins/'.str_replace('.', '', $this->foldername).'/screenshot.png')) {
            return null;
        }

        return 'data:'.mime_content_type($image).';base64,'.base64_encode(file_get_contents($image));
    }

    public function getPluginImageData(): string
    {
        if (! empty($this->imageUrl) && $this->imageUrl != 'false') {
            return $this->imageUrl;
        }

        if (($ownPicture = $this->ownPicture()) !== null) {
            return $ownPicture;
        }

        $image = APP_ROOT.'/public/dist/images/svg/undraw_search_app_oso2.svg';
        $imageData = base64_encode(file_get_contents($image));

        return 'data: '.mime_content_type($image).';base64,'.$imageData;
    }

    /**
     * Whether the plugin has a settings page of its own ("/{plugin}/settings"). A marketplace plugin
     * keeps its files inside its .phar archive, a plugin added by hand in its folder.
     *
     * @param  string  $pluginDirectory  Where the plugins are.
     */
    public function hasSettingsPage(string $pluginDirectory = APP_ROOT.'/app/Plugins'): bool
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $this->foldername) !== 1) {
            return false;
        }

        $path = "{$pluginDirectory}/{$this->foldername}";

        return is_file("{$path}/Controllers/Settings.php")
            || (is_file("{$path}/{$this->foldername}.phar") && @file_exists("phar://{$path}/{$this->foldername}.phar/Controllers/Settings.php"));
    }

    public function getPrice(): string
    {
        if (! empty($this->startingPrice)) {
            return __('text.starting_at').' '.$this->startingPrice;
        }

        return '';
    }

    public function getCalulatedMonthlyPrice(): string
    {
        if (! empty($this->calculatedMonthlyPrice)) {
            return $this->calculatedMonthlyPrice;
        }

        return '';
    }

    public function getType(): string
    {
        $this->type = $this->format === 'phar'
            ? $this->type = 'marketplace'
            : $this->type = 'custom';

        return $this->type;
    }

    public function getIdentifier(): string
    {
        if (isset($this->identifier) && $this->identifier !== '') {
            return $this->identifier;
        }

        // There are circumstances where name needs to be used. The root cause has been fixed and identifier should
        // be set most of the time however in rare circumstances we need to make sure the name is built correctly
        $name = Str::replace('/', '_', Str::lower($this->name));
        if (Str::contains($name, '_') === false) {
            $name = 'leantime_'.$name;
        }

        return $name;
    }
}
