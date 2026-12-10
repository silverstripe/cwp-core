<?php

namespace CWP\Core\Tests\Config\ConfigFeatureTest;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * An unrelated extension that must survive disabling a feature.
 */
class OtherExtension extends Extension implements TestOnly
{
}
