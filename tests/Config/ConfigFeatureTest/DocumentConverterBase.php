<?php

namespace CWP\Core\Tests\Config\ConfigFeatureTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Model\ModelData;

/**
 * Stands in for an ancestor of the project's Page class, which carries an extension of its own.
 */
class DocumentConverterBase extends ModelData implements TestOnly
{
    private static $extensions = [
        OtherExtension::class,
    ];
}
