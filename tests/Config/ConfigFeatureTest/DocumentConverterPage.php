<?php

namespace CWP\Core\Tests\Config\ConfigFeatureTest;

/**
 * Stands in for the project's Page class, which the test suite does not have.
 */
class DocumentConverterPage extends DocumentConverterBase
{
    private static $extensions = [
        ConverterExtension::class,
    ];
}
