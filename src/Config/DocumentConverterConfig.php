<?php

namespace CWP\Core\Config;

/**
 * Lets CMS authors import a Word document into a page, using the platform's Docvert service.
 *
 * Applied in _config/documentconverter.yml, and only where silverstripe/documentconverter is
 * installed and DOCVERT_USERNAME is set. Disabling removes the import from the page edit form.
 */
class DocumentConverterConfig
{
    use FeatureToggle;

    /**
     * The page class the document converter extension is applied to.
     *
     * @config
     */
    private static string $page_class = 'Page';

    /**
     * @config
     */
    private static string $page_extension = 'SilverStripe\DocumentConverter\PageExtension';

    /**
     * Put back the configuration this feature changes, when its flag is off
     */
    public static function apply(): void
    {
        $pageClass = static::config()->get('page_class');
        if (static::isEnabled() || !class_exists($pageClass)) {
            return;
        }

        static::removeFromArray($pageClass, 'extensions', [static::config()->get('page_extension')]);
    }
}
