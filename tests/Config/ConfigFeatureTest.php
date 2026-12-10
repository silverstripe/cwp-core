<?php

namespace CWP\Core\Tests\Config;

use CWP\Core\Config\CmsStylesConfig;
use CWP\Core\Config\DocumentConverterConfig;
use CWP\Core\Config\LocaleConfig;
use CWP\Core\Config\LoggingConfig;
use CWP\Core\Config\MemberSecurityConfig;
use CWP\Core\Config\OEmbedConfig;
use CWP\Core\Config\PasswordEncryptionConfig;
use CWP\Core\Config\PasswordFieldConfig;
use CWP\Core\Config\PasswordStrengthConfig;
use CWP\Core\Config\QueuedJobsConfig;
use CWP\Core\Config\SessionConfig;
use CWP\Core\Config\SslConfig;
use CWP\Core\Config\TextExtractionConfig;
use CWP\Core\Tests\Config\ConfigFeatureTest\ConverterExtension;
use CWP\Core\Tests\Config\ConfigFeatureTest\DocumentConverterPage;
use CWP\Core\Tests\Config\ConfigFeatureTest\OtherExtension;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use SilverStripe\Admin\LeftAndMain;
use SilverStripe\Assets\File;
use SilverStripe\Control\Middleware\CanonicalURLMiddleware;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\PasswordField;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use SilverStripe\Security\Validation\EntropyPasswordValidator;
use SilverStripe\Security\Validation\PasswordValidator;
use SilverStripe\Security\Validation\RulesPasswordValidator;
use SilverStripe\i18n\i18n;
use Symfony\Component\Yaml\Yaml;

/**
 * Covers the feature classes that own configuration rather than behaviour. Each applies its
 * defaults through YAML and only acts on apply() when its flag is off, so these tests assert what
 * the site is left with once a feature has been disabled.
 */
class ConfigFeatureTest extends SapphireTest
{
    protected $usesDatabase = false;

    /**
     * Check enabled features leave the module's session timeout and lockout threshold in place
     */
    public function testDefaultsAreLeftInPlaceWhileEnabled()
    {
        SessionConfig::apply();
        MemberSecurityConfig::apply();

        $this->assertSame(1440, Config::inst()->get(Session::class, 'timeout'));
        $this->assertSame(5, Config::inst()->get(Member::class, 'lock_out_after_incorrect_logins'));
    }

    /**
     * Check every feature class ships with its flag on
     */
    public function testEveryFeatureIsEnabledByDefault()
    {
        foreach ($this->featureClasses() as $class) {
            $this->assertTrue(
                $class::isEnabled(),
                $class . ' should ship enabled, so an existing project is unaffected'
            );
        }
    }

    /**
     * Check disabling SessionConfig restores the framework's session timeout and keepalive ping
     */
    public function testDisablingSessionConfigRestoresFrameworkDefaults()
    {
        Config::modify()->set(SessionConfig::class, 'enabled', false);
        SessionConfig::apply();

        $this->assertSame(0, Config::inst()->get(Session::class, 'timeout'));
        $this->assertTrue(Config::inst()->get(LeftAndMain::class, 'session_keepalive_ping'));
    }

    /**
     * Check disabling a feature leaves a value the project configured itself
     */
    public function testDisablingAFeatureLeavesAProjectConfiguredValueAlone()
    {
        Config::modify()->set(Session::class, 'timeout', 3600);
        Config::modify()->set(SessionConfig::class, 'enabled', false);
        SessionConfig::apply();

        $this->assertSame(
            3600,
            Config::inst()->get(Session::class, 'timeout'),
            'Only the value this module set is reverted'
        );
    }

    /**
     * Check disabling MemberSecurityConfig restores the framework's lockout threshold
     */
    public function testDisablingMemberSecurityConfigRestoresFrameworkDefaults()
    {
        Config::modify()->set(MemberSecurityConfig::class, 'enabled', false);
        MemberSecurityConfig::apply();

        $this->assertSame(10, Config::inst()->get(Member::class, 'lock_out_after_incorrect_logins'));
    }

    /**
     * Check disabling LocaleConfig restores the framework's default locale
     */
    public function testDisablingLocaleConfigRestoresFrameworkDefault()
    {
        // The test suite runs on en_US, so put the module's own value back before disabling
        Config::modify()->set(i18n::class, 'default_locale', 'en_GB');
        Config::modify()->set(LocaleConfig::class, 'enabled', false);
        LocaleConfig::apply();

        $this->assertSame('en_US', Config::inst()->get(i18n::class, 'default_locale'));
    }

    /**
     * Check disabling PasswordFieldConfig restores the framework's autocomplete setting
     */
    public function testDisablingPasswordFieldConfigRestoresFrameworkDefault()
    {
        $this->assertFalse(Config::inst()->get(PasswordField::class, 'autocomplete'));

        Config::modify()->set(PasswordFieldConfig::class, 'enabled', false);
        PasswordFieldConfig::apply();

        $this->assertNull(Config::inst()->get(PasswordField::class, 'autocomplete'));
    }

    /**
     * Check disabling PasswordEncryptionConfig restores blowfish hashing
     */
    public function testDisablingPasswordEncryptionConfigRestoresFrameworkDefault()
    {
        $this->assertSame('pbkdf2_sha512', Config::inst()->get(Security::class, 'password_encryption_algorithm'));

        Config::modify()->set(PasswordEncryptionConfig::class, 'enabled', false);
        PasswordEncryptionConfig::apply();

        $this->assertSame('blowfish', Config::inst()->get(Security::class, 'password_encryption_algorithm'));
    }

    /**
     * Check the NZISM password strength rules are set through config
     */
    public function testPasswordStrengthConfigAppliesNzismRules()
    {
        $this->assertSame(10, Config::inst()->get(RulesPasswordValidator::class, 'min_length'));
        $this->assertSame(3, Config::inst()->get(RulesPasswordValidator::class, 'min_test_score'));
        $this->assertSame(6, Config::inst()->get(PasswordValidator::class, 'historic_count'));
    }

    /**
     * Check disabling PasswordStrengthConfig restores the entropy validator
     */
    public function testDisablingPasswordStrengthConfigRestoresEntropyValidator()
    {
        // SapphireTest::setUp() calls Member::set_password_validator(null), which removes this
        // service outright, so put back what _config/security.yml sets before disabling.
        $this->setModulePasswordValidatorSpec();
        Config::modify()->set(PasswordStrengthConfig::class, 'enabled', false);
        PasswordStrengthConfig::apply();

        $spec = Config::inst()->get(Injector::class, PasswordValidator::class);

        $this->assertSame(EntropyPasswordValidator::class, $spec['class']);
        $this->assertEmpty($spec['properties'] ?? []);
        $this->assertSame(8, Config::inst()->get(RulesPasswordValidator::class, 'min_length'));
    }

    /**
     * Check the login and API URL patterns and environments are set on the canonical URL middleware
     */
    public function testSslConfigForcesSslOnLoginAndApiUrls()
    {
        $spec = Config::inst()->get(Injector::class, CanonicalURLMiddleware::class);

        // ForceSSL itself is switched off again on dev, where the test suite runs
        $this->assertSame(['/^Security/', '/^api/'], $spec['properties']['ForceSSLPatterns']);
        $this->assertSame(['live', 'test'], $spec['properties']['EnabledEnvs']);
    }

    /**
     * Check disabling SslConfig turns ForceSSL off and drops its patterns and environments
     */
    public function testDisablingSslConfigStopsForcingSsl()
    {
        Config::modify()->set(SslConfig::class, 'enabled', false);
        $this->forceSslOn();
        SslConfig::apply();

        $spec = Config::inst()->get(Injector::class, CanonicalURLMiddleware::class);

        $this->assertFalse($spec['properties']['ForceSSL']);
        $this->assertArrayNotHasKey('ForceSSLPatterns', $spec['properties']);
        $this->assertArrayNotHasKey('EnabledEnvs', $spec['properties']);
    }

    /**
     * The redirect domain is stored as an unresolved backtick string, so it has to be matched as one.
     */
    public function testDisablingSslConfigDropsTheSecureDomain()
    {
        Config::modify()->set(SslConfig::class, 'enabled', false);
        $this->forceSslOn();
        Config::modify()->merge(Injector::class, CanonicalURLMiddleware::class, [
            'properties' => ['ForceSSLDomain' => '`CWP_SECURE_DOMAIN`'],
        ]);
        SslConfig::apply();

        $spec = Config::inst()->get(Injector::class, CanonicalURLMiddleware::class);

        $this->assertArrayNotHasKey('ForceSSLDomain', $spec['properties']);
    }

    /**
     * ForceSSL with no patterns redirects every URL rather than none, so the patterns can only be
     * taken away together with ForceSSL itself.
     */
    public function testDisablingSslConfigLeavesAProjectsOwnForceSslAlone()
    {
        $this->forceSslOn();
        $this->setInjectorProperty(CanonicalURLMiddleware::class, 'ForceSSL', 'onlyOnTuesdays');
        Config::modify()->set(SslConfig::class, 'enabled', false);
        SslConfig::apply();

        $spec = Config::inst()->get(Injector::class, CanonicalURLMiddleware::class);

        $this->assertSame('onlyOnTuesdays', $spec['properties']['ForceSSL']);
        $this->assertSame(
            ['/^Security/', '/^api/'],
            $spec['properties']['ForceSSLPatterns'],
            'Dropping the patterns on their own would force HTTPS on every URL'
        );
    }

    /**
     * Check disabling PasswordStrengthConfig leaves a project's own validator class alone
     */
    public function testDisablingPasswordStrengthConfigLeavesAProjectsOwnValidatorAlone()
    {
        $this->setModulePasswordValidatorSpec();
        $this->setInjectorKey(PasswordValidator::class, 'class', 'App\Security\StrictPasswordValidator');
        Config::modify()->set(PasswordStrengthConfig::class, 'enabled', false);
        PasswordStrengthConfig::apply();

        $spec = Config::inst()->get(Injector::class, PasswordValidator::class);

        $this->assertSame('App\Security\StrictPasswordValidator', $spec['class']);
    }

    /**
     * Check disabling CmsStylesConfig removes only the CWP stylesheet
     */
    public function testDisablingCmsStylesConfigOnlyRemovesTheCwpStylesheet()
    {
        Config::modify()->merge(LeftAndMain::class, 'extra_requirements_css', ['app:css/admin.css']);
        Config::modify()->set(CmsStylesConfig::class, 'enabled', false);
        CmsStylesConfig::apply();

        $css = Config::inst()->get(LeftAndMain::class, 'extra_requirements_css');

        $this->assertNotContains('cwp/cwp-core:css/custom.css', $css);
        $this->assertContains('app:css/admin.css', $css);
    }

    /**
     * extra_requirements_css also takes a map of stylesheet to options. Renumbering that on the way
     * past turns each option array into a filename, and the CMS fatals on the next request.
     */
    public function testDisablingCmsStylesConfigKeepsTheKeysOnAKeyedStylesheetList()
    {
        Config::modify()->merge(LeftAndMain::class, 'extra_requirements_css', [
            'app:css/admin.css' => ['media' => 'screen'],
        ]);
        Config::modify()->set(CmsStylesConfig::class, 'enabled', false);
        CmsStylesConfig::apply();

        $css = Config::inst()->get(LeftAndMain::class, 'extra_requirements_css');

        $this->assertSame(['media' => 'screen'], $css['app:css/admin.css']);
        $this->assertNotContains('cwp/cwp-core:css/custom.css', $css);
    }

    /**
     * The same list keyed by stylesheet, with this module's own entry as one of the keys.
     */
    public function testDisablingCmsStylesConfigRemovesTheCwpStylesheetWhenItIsAKey()
    {
        Config::modify()->set(LeftAndMain::class, 'extra_requirements_css', [
            'cwp/cwp-core:css/custom.css' => ['media' => 'screen'],
            'app:css/admin.css' => ['media' => 'print'],
        ]);
        Config::modify()->set(CmsStylesConfig::class, 'enabled', false);
        CmsStylesConfig::apply();

        $css = Config::inst()->get(LeftAndMain::class, 'extra_requirements_css');

        $this->assertArrayNotHasKey('cwp/cwp-core:css/custom.css', $css);
        $this->assertArrayHasKey('app:css/admin.css', $css);
    }

    /**
     * Check disabling OEmbedConfig drops the proxy and keeps the client class
     */
    public function testDisablingOEmbedConfigLeavesTheServiceUsable()
    {
        $service = OEmbedConfig::config()->get('client_service');

        // _config/oembed.yml is skipped on dev, where the test suite runs, so put back what it
        // would have set. The backticks are deliberate: Injector resolves those to environment
        // variables when it builds the service, so the config layer holds them literally, and
        // seeding a resolved value here would pass against a guard that can never match.
        $this->setInjectorKey($service, 'class', 'GuzzleHttp\Client');
        $this->setInjectorKey($service, 'constructor', [
            ['proxy' => '`SS_OUTBOUND_PROXY`:`SS_OUTBOUND_PROXY_PORT`'],
        ]);

        Config::modify()->set(OEmbedConfig::class, 'enabled', false);
        OEmbedConfig::apply();

        $spec = Config::inst()->get(Injector::class, $service);

        $this->assertArrayNotHasKey('constructor', $spec);
        $this->assertSame('GuzzleHttp\Client', $spec['class'], 'The class the framework defines is left in place');
    }

    /**
     * The proxy value is composed from environment variables, and Injector resolves those only
     * when it builds the service. Reading it back from config yields the unresolved string, so
     * that is what the teardown has to compare against.
     */
    public function testOEmbedConfigComparesAgainstTheUnresolvedProxyValue()
    {
        $service = OEmbedConfig::config()->get('client_service');

        Environment::setEnv('SS_OUTBOUND_PROXY', 'http://proxy.example.com');
        Environment::setEnv('SS_OUTBOUND_PROXY_PORT', '3128');

        $this->setInjectorKey($service, 'class', 'GuzzleHttp\Client');
        $this->setInjectorKey($service, 'constructor', [
            ['proxy' => '`SS_OUTBOUND_PROXY`:`SS_OUTBOUND_PROXY_PORT`'],
        ]);

        Config::modify()->set(OEmbedConfig::class, 'enabled', false);
        OEmbedConfig::apply();

        $spec = Config::inst()->get(Injector::class, $service);

        $this->assertArrayNotHasKey(
            'constructor',
            $spec,
            'The proxy argument is dropped even though the environment variables are set'
        );
    }

    /**
     * A project that configured its own proxy keeps it, the same as every other feature here.
     */
    public function testDisablingOEmbedConfigLeavesAProjectsOwnProxyAlone()
    {
        $service = OEmbedConfig::config()->get('client_service');

        $this->setInjectorKey($service, 'class', 'GuzzleHttp\Client');
        $this->setInjectorKey($service, 'constructor', [
            ['proxy' => 'http://project-proxy.example.com:8080'],
        ]);

        Config::modify()->set(OEmbedConfig::class, 'enabled', false);
        OEmbedConfig::apply();

        $spec = Config::inst()->get(Injector::class, $service);

        $this->assertSame(
            [['proxy' => 'http://project-proxy.example.com:8080']],
            $spec['constructor'],
            'A proxy this module did not set is left in place'
        );
    }

    /**
     * Where this module overrides a service another module defines, disabling has to put that
     * module's value back. Dropping the key would leave the service with nothing to build.
     */
    public function testDisablingTextExtractionConfigReturnsTheCacheToTheModulesOwnImplementation()
    {
        $service = TextExtractionConfig::config()->get('cache_service');
        $this->setInjectorKey($service, 'class', TextExtractionConfig::config()->get('cache_class'));

        Config::modify()->set(TextExtractionConfig::class, 'enabled', false);
        TextExtractionConfig::apply();

        $spec = Config::inst()->get(Injector::class, $service);

        $this->assertSame(
            TextExtractionConfig::config()->get('cache_class_default'),
            $spec['class'],
            'The service name is an interface, so it cannot be left without a class'
        );
    }

    /**
     * Check disabling QueuedJobsConfig puts the runner back to the queued jobs module's default
     */
    public function testDisablingQueuedJobsConfigReturnsTheRunnerToTheModulesOwnDefault()
    {
        $service = QueuedJobsConfig::config()->get('service');
        Config::modify()->merge(Injector::class, $service, [
            'properties' => ['queueRunner' => QueuedJobsConfig::config()->get('runner')],
        ]);

        Config::modify()->set(QueuedJobsConfig::class, 'enabled', false);
        QueuedJobsConfig::apply();

        $spec = Config::inst()->get(Injector::class, $service);

        $this->assertSame(
            QueuedJobsConfig::config()->get('runner_default'),
            $spec['properties']['queueRunner'],
            'A service with no runner cannot process jobs at all'
        );
    }

    /**
     * Check disabling LoggingConfig takes the syslog handler off the built logger and keeps any other handler
     */
    public function testDisablingLoggingConfigRemovesOnlyTheSyslogHandler()
    {
        $syslog = Injector::inst()->get(LoggingConfig::config()->get('handler_service'));
        $other = new TestHandler();
        Injector::inst()->registerService(new Logger('test', [$syslog, $other]), LoggerInterface::class);

        Config::modify()->set(LoggingConfig::class, 'enabled', false);
        LoggingConfig::apply();

        $this->assertSame([$other], Injector::inst()->get(LoggerInterface::class)->getHandlers());
    }

    /**
     * Check disabling LoggingConfig leaves the framework handler alone when its own handler is not configured
     */
    public function testDisablingLoggingConfigSkipsAnUnconfiguredHandlerService()
    {
        $framework = Injector::inst()->get(HandlerInterface::class);
        $other = new TestHandler();
        Injector::inst()->registerService(new Logger('test', [$framework, $other]), LoggerInterface::class);

        Config::modify()->set(LoggingConfig::class, 'handler_service', 'Monolog\Handler\HandlerInterface.missing');
        Config::modify()->set(LoggingConfig::class, 'enabled', false);
        LoggingConfig::apply();

        $this->assertSame([$framework, $other], Injector::inst()->get(LoggerInterface::class)->getHandlers());
    }

    /**
     * Check disabling DocumentConverterConfig removes only the converter extension from the page class
     */
    public function testDisablingDocumentConverterConfigRemovesOnlyItsExtension()
    {
        Config::modify()->set(DocumentConverterConfig::class, 'page_class', DocumentConverterPage::class);
        Config::modify()->set(DocumentConverterConfig::class, 'page_extension', ConverterExtension::class);
        Config::modify()->set(DocumentConverterPage::class, 'extensions', [
            OtherExtension::class,
            ConverterExtension::class,
        ]);

        Config::modify()->set(DocumentConverterConfig::class, 'enabled', false);
        DocumentConverterConfig::apply();

        $this->assertSame(
            [OtherExtension::class],
            Config::inst()->get(DocumentConverterPage::class, 'extensions')
        );
    }

    /**
     * Check disabling a feature keeps the extensions a class inherits from its parent
     */
    public function testDisablingAFeatureKeepsInheritedExtensions()
    {
        Config::modify()->set(DocumentConverterConfig::class, 'page_class', DocumentConverterPage::class);
        Config::modify()->set(DocumentConverterConfig::class, 'page_extension', ConverterExtension::class);

        $this->assertSame(
            [OtherExtension::class, ConverterExtension::class],
            DocumentConverterPage::get_extensions()
        );

        Config::modify()->set(DocumentConverterConfig::class, 'enabled', false);
        DocumentConverterConfig::apply();

        $this->assertSame([OtherExtension::class], DocumentConverterPage::get_extensions());
    }

    /**
     * Check the YAML values each feature compares against match the copies held in its PHP config
     */
    public function testFeatureConfigMatchesTheModuleYaml()
    {
        $core = $this->moduleYaml('config.yml', 'cwpcoreconfig');
        $this->assertContains(
            CmsStylesConfig::config()->get('stylesheet'),
            $core[LeftAndMain::class]['extra_requirements_css']
        );

        $page = $this->moduleYaml('documentconverter.yml', 'cwpdocumentconverterconfig');
        $this->assertContains(DocumentConverterConfig::config()->get('page_extension'), $page['Page']['extensions']);

        $logging = $this->moduleYaml('logging.yml', 'cwpcorelogging')[Injector::class];
        $this->assertSame(
            ['pushHandler', ['%$' . LoggingConfig::config()->get('handler_service')]],
            $logging[LoggerInterface::class]['calls'][LoggingConfig::config()->get('handler_call')]
        );

        $oembed = $this->moduleYaml('oembed.yml', 'cwpoembedconfig')[Injector::class];
        $this->assertSame(
            [['proxy' => OEmbedConfig::config()->get('proxy')]],
            $oembed[OEmbedConfig::config()->get('client_service')]['constructor']
        );

        $strength = $this->moduleYaml('security.yml', 'cwppasswordstrength')[Injector::class];
        $this->assertSame(
            PasswordStrengthConfig::config()->get('validator_properties'),
            $strength[PasswordValidator::class]['properties']
        );

        $queuedJobs = $this->moduleYaml('queuedjobs.yml', 'cwpqueuedjobsconfig')[Injector::class];
        $this->assertSame(
            QueuedJobsConfig::config()->get('runner'),
            $queuedJobs[QueuedJobsConfig::config()->get('service')]['properties']['queueRunner']
        );

        $ssl = $this->moduleYaml('security.yml', 'cwpsecurity')[Injector::class][CanonicalURLMiddleware::class];
        $this->assertTrue($ssl['properties']['ForceSSL']);
        $this->assertSame(SslConfig::config()->get('patterns'), $ssl['properties']['ForceSSLPatterns']);
        $this->assertSame(SslConfig::config()->get('enabled_envs'), $ssl['properties']['EnabledEnvs']);
        $domain = $this->moduleYaml('security.yml', 'cwpsslredirectdomain')[Injector::class];
        $this->assertSame(
            SslConfig::config()->get('secure_domain'),
            $domain[CanonicalURLMiddleware::class]['properties']['ForceSSLDomain']
        );

        $textExtraction = $this->moduleYaml('textextraction.yml', 'cwptextextraction');
        $this->assertSame(
            TextExtractionConfig::config()->get('cache_class'),
            $textExtraction[Injector::class][TextExtractionConfig::config()->get('cache_service')]['class']
        );
        $this->assertContains(
            TextExtractionConfig::config()->get('file_extension'),
            $textExtraction[File::class]['extensions']
        );
    }

    /**
     * Check each feature reverts the exact value its YAML sets back to the framework default
     */
    public function testDisablingRevertsTheValueTheModuleYamlSets()
    {
        $cases = [
            [SessionConfig::class, Session::class, 'timeout', 'config.yml', 'cwpcoreconfig'],
            [SessionConfig::class, LeftAndMain::class, 'session_keepalive_ping', 'config.yml', 'cwpcoreconfig'],
            [PasswordFieldConfig::class, PasswordField::class, 'autocomplete', 'config.yml', 'cwpcoreconfig'],
            [
                MemberSecurityConfig::class,
                Member::class,
                'lock_out_after_incorrect_logins',
                'config.yml',
                'cwpcoreconfig',
            ],
            [LocaleConfig::class, i18n::class, 'default_locale', 'config.yml', 'cwplocaleconfig'],
            [
                PasswordEncryptionConfig::class,
                Security::class,
                'password_encryption_algorithm',
                'encryptors.yml',
                'cwpencryptors',
            ],
            [
                PasswordStrengthConfig::class,
                RulesPasswordValidator::class,
                'min_length',
                'security.yml',
                'cwppasswordstrength',
            ],
            [
                PasswordStrengthConfig::class,
                RulesPasswordValidator::class,
                'min_test_score',
                'security.yml',
                'cwppasswordstrength',
            ],
        ];

        foreach ($cases as [$feature, $class, $name, $file, $block]) {
            $moduleValue = $this->moduleYaml($file, $block)[$class][$name];
            $default = (new ReflectionClass($class))->getDefaultProperties()[$name] ?? null;
            $this->assertNotSame($default, $moduleValue, "$class.$name must differ from its default to be checked");

            Config::modify()->set($class, $name, $moduleValue);
            Config::modify()->set($feature, 'enabled', false);
            $feature::apply();

            $this->assertSame($default, Config::inst()->get($class, $name), "$feature did not revert $class.$name");
        }
    }

    /**
     * Every feature class has to appear in _config/features.yml, which the README points at as the
     * one place to see what this module does.
     */
    public function testEveryFeatureClassIsListedInTheFeaturesConfig()
    {
        $features = file_get_contents(__DIR__ . '/../../_config/features.yml');

        foreach ($this->featureClasses() as $class) {
            $this->assertStringContainsString(
                $class . ":\n  enabled: true",
                $features,
                $class . ' is missing from _config/features.yml'
            );
        }
    }

    /**
     * @return string[]
     */
    private function featureClasses(): array
    {
        $classes = [];
        foreach (glob(__DIR__ . '/../../src/Config/*Config.php') as $file) {
            $classes[] = 'CWP\\Core\\Config\\' . basename($file, '.php');
        }

        $this->assertNotEmpty($classes);

        return $classes;
    }

    /**
     * Parse one named block of this module's YAML, whatever environment or modules it is limited to
     */
    private function moduleYaml(string $file, string $name): array
    {
        $chunks = preg_split('/^---\s*$/m', file_get_contents(__DIR__ . '/../../_config/' . $file));
        $chunks = array_values(array_filter($chunks, fn ($chunk) => trim($chunk) !== ''));

        foreach ($chunks as $i => $chunk) {
            $header = Yaml::parse($chunk);
            if (is_array($header) && (array_change_key_case($header)['name'] ?? null) === $name) {
                return Yaml::parse($chunks[$i + 1]);
            }
        }

        $this->fail("No block named $name in _config/$file");
    }

    /**
     * Write one top level key of an Injector service definition, the way a project's own YAML would.
     */
    private function setInjectorKey(string $service, string $key, mixed $value): void
    {
        $spec = Config::inst()->get(Injector::class, $service);
        $spec = is_array($spec) ? $spec : [];
        $spec[$key] = $value;

        Config::modify()->set(Injector::class, $service, $spec);
    }

    /**
     * Write one property of an Injector service definition, the way a project's own YAML would.
     */
    private function setInjectorProperty(string $service, string $property, mixed $value): void
    {
        $spec = Config::inst()->get(Injector::class, $service);
        $spec = is_array($spec) ? $spec : [];
        $spec['properties'][$property] = $value;

        Config::modify()->set(Injector::class, $service, $spec);
    }

    /**
     * The password validator service as _config/security.yml defines it.
     */
    private function setModulePasswordValidatorSpec(): void
    {
        Config::modify()->set(Injector::class, PasswordValidator::class, [
            'class' => RulesPasswordValidator::class,
            'properties' => PasswordStrengthConfig::config()->get('validator_properties'),
        ]);
    }

    /**
     * The test suite runs on dev, where _config/security.yml switches ForceSSL back off. Put the
     * test and live value back so there is something for SslConfig to turn off.
     */
    private function forceSslOn(): void
    {
        Config::modify()->merge(Injector::class, CanonicalURLMiddleware::class, [
            'properties' => ['ForceSSL' => true],
        ]);
    }
}
