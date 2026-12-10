<?php

namespace CWP\Core\Tests\Config\ConfigFeatureTest;

use SilverStripe\Core\Config\Configurable;
use SilverStripe\Dev\TestOnly;

/**
 * Stands in for the project's Page class, which the test suite does not have.
 */
class DocumentConverterPage implements TestOnly
{
    use Configurable;

    private static array $extensions = [];
}
