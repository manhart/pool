<?php
/*
 * This file is part of POOL (PHP Object-Oriented Library)
 *
 * (c) Alexander Manhart <alexander@manhart-it.de>
 *
 * For a list of contributors, please see the CONTRIBUTORS.md file
 * @see https://github.com/manhart/pool/blob/master/CONTRIBUTORS.md
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code, or visit the following link:
 * @see https://github.com/manhart/pool/blob/master/LICENSE
 *
 * For more information about this project:
 * @see https://github.com/manhart/pool
 */

declare(strict_types = 1);

namespace pool\classes\Core;

use Closure;
use Exception;
use Log;
use Locale;
use pool\classes\Cache\Memory;
use pool\classes\Core\{Http\Request, Input\Cookie, Input\Input, Input\Session};
use pool\classes\Exception\{FileNotFoundException, InvalidArgumentException, ModulNotFoundException, RuntimeException, SessionDisabledException, TemplateNotFoundException};
use pool\classes\GUI\{Builtin\GUI_CustomFrame, GUI_Module};
use pool\classes\Language;
use pool\classes\translator\{TranslationProviderFactory, TranslationProviderFactory_nop, TranslationProviderFactory_ResourceFile, Translator};
use pool\guis\GUI_HeadData\GUI_HeadData;
use pool\utils\HtmlMinifier;
use Template;
use Throwable;

use function addEndingSlash;
use function array_merge;
use function assert;
use function basename;
use function buildDirPath;
use function buildFilePath;
use function count;
use function date_default_timezone_get;
use function defined;
use function explode;
use function extension_loaded;
use function fastcgi_finish_request;
use function file_exists;
use function flush;
use function function_exists;
use function hasHtmlContentType;
use function header;
use function ini_get;
use function ini_set;
use function is_dir;
use function is_null;
use function is_subclass_of;
use function json_encode;
use function makeRelativePathsFrom;
use function microtime;
use function ob_end_flush;
use function ob_get_level;
use function readDirs;
use function register_shutdown_function;
use function reset;
use function session_status;
use function strrpos;
use function substr;
use function trim;

use const PHP_SESSION_ACTIVE;
use const PHP_SESSION_DISABLED;
use const PHP_SESSION_NONE;
use const pool\PWD_TILL_GUIS;
use const pool\PWD_TILL_JS;
use const pool\PWD_TILL_SKINS;

/**
 * Class Weblication represents the main class of a web application
 *
 * @package pool\classes\Core
 * @since 2003-07-10
 */
class Weblication extends Component
{
    public const string REQUEST_PARAM_MODULE = 'module';
    public const string REQUEST_PARAM_METHOD = 'method';
    public const string REQUEST_PARAM_SCHEMA = 'schema';

    /**
     * Is this request an ajax call?
     */
    private static bool $isAjax = false;

    /**
     * Titel der Weblication
     *
     * @var string
     */
    private string $title = '';

    /**
     * @var string class name of the module that is started as main module
     */
    protected string $launchModule = GUI_CustomFrame::class;

    /**
     * Contains the first loaded GUI_Module
     *
     * @var GUI_Module $Main
     * @see Weblication::run()
     */
    private GUI_Module $Main;

    /**
     * @noinspection PhpGetterAndSetterCanBeReplacedWithPropertyHooksInspection
     */
    private ?GUI_CustomFrame $Frame = null;

    /**
     * Session object
     *
     * @var Session|null $Session
     */
    public ?Session $Session = null;

    /**
     * @var static|null
     */
    private static ?Weblication $Instance = null;

    /**
     * Client-side path to the pool
     *
     * @var string
     */
    private string $poolClientSideRelativePath = 'pool';

    /**
     * Server-side path to the pool
     *
     * @var string
     */
    private string $poolServerSideRelativePath = 'pool';

    /**
     * Skin / Theme (Designvorlage bzw. Bilderordner)
     *
     * @var string
     */
    private string $skin = 'default';

    /**
     * @noinspection PhpGetterAndSetterCanBeReplacedWithPropertyHooksInspection
     */
    private ?array $skins = null;

    /**
     * Schema / Layout (index ist das Standard-Schema)
     *
     * @var string
     */
    protected string $schema = 'index';

    /**
     * @var string Default charset
     */
    private string $charset = 'utf-8';

    /**
     * @var int one of HtmlMinifier::MODE_OFF|HtmlMinifier::MODE_LEAN|HtmlMinifier::MODE_FULL
     */
    private int $htmlMinify = HtmlMinifier::MODE_OFF;

    /**
     * Directory for optional raw AJAX payload recording.
     */
    private string $ajaxPayloadRecordDir = '';

    /**
     * @var Closure[]
     */
    private array $afterResponseCallbacks = [];

    private bool $shutdownHandlerRegistered = false;

    private bool $pageSpeedMeasurementScheduled = false;

    /**
     * @var array options forwarded to {@see HtmlMinifier::minify()}
     */
    private array $htmlMinifyOptions = [];

    /**
     * @var int Default charset
     */
    private int $progId = 0;

    private string $cssFolder = 'css';

    /**
     * @var Input central data container for runtime data exchange between classes/modules.
     */
    protected Input $context;

    /**
     * @var bool|null xdebug enabled
     */
    private ?bool $xdebug = null;

    private string $commonSkinFolder = 'common';

    /**
     * Stores file accesses temporarily. Prevents many file accesses
     *
     * @var array|null
     */
    private ?array $hasCommonSkinFolder = null;

    /**
     * Stores file accesses temporarily. Prevents many file accesses
     *
     * @var array
     */
    private array $hasSkinFolder = [];

    /**
     * @var string language code
     */
    private string $language = '';

    /**
     * @var string an identifier used to get language, culture, or regionally-specific behavior
     */
    private string $locale = '';

    /**
     * @var string used as fallback
     */
    private string $defaultLocale = 'en_US';

    /**
     * @var string version of the application
     */
    private string $version = '';

    /**
     * Cookie for the application
     *
     * @var Cookie|null
     * @noinspection PhpGetterAndSetterCanBeReplacedWithPropertyHooksInspection
     */
    private ?Cookie $Cookie = null;

    /**
     * locale unchanged / as is.
     */
    public const int LOCALE_UNCHANGED = 0;
    /**
     * ISO-3166 Country Code. If a locale does not have a region, the best fitting one is taken.
     */
    public const int LOCALE_FORCE_REGION = 1;
    /**
     * The application's charset is appended if no charset is attached to the locale.
     */
    public const int LOCALE_FORCE_CHARSET = 2;
    /**
     * Removes possible charsets.
     */
    public const int LOCALE_WITHOUT_CHARSET = 4;

    /**
     * @var array all possible default formats
     */
    private array $formats = [
        'php.time' => 'H:i',
        'php.date' => 'd.m.Y',
        'php.sec' => 's',
        'php.date.time' => 'd.m.Y H:i',
        'php.date.time.sec' => 'd.m.Y H:i:s',
        'php.date.time.us6' => 'd.m.Y H:i:s.u',
        'strftime.time' => '%H:%M', // needed in js
        'strftime.date' => '%d.%m.%Y', // needed in js
        'strftime.date.time' => '%d.%m.%Y %H:%M', // needed in js
        'strftime.date.time.short' => '%d.%m.%y %H:%M', // needed in js
        'strftime.date.time.sec' => '%d.%m.%Y %H:%M:%S', // needed in js
        'luxon.date.time' => 'dd.MM.yyyy HH:mm', // needed for timezone-aware date formatting in js
        'moment.date' => 'DD.MM.YYYY', // needed for moment js
        'moment.date.time' => 'DD.MM.YYYY HH:mm', // needed for moment js
        'moment.date.time.sec' => 'DD.MM.YYYY HH:mm:ss', // needed for moment js
        'mysql.date_format.date' => '%d.%m%.%Y',
        'mysql.date_format.date.time' => '%d.%m%.%Y %H:%i',
        'mysql.date_format.date.time.sec' => '%d.%m%.%Y %T',
        'number' => [
            'decimals' => 2,
            'decimal_separator' => ',',
            'thousands_separator' => '.',
        ],
    ];

    protected Translator $translator;

    /**
     * Set to true after initialization of the application settings
     *
     * @var true
     */
    private bool $isInitialized = false;

    /**
     * @var Memory|null Cache (Memcached)
     */
    private ?Memory $memory = null;

    /**
     * @var int Cache time to live
     */
    private const int CACHE_TTL = 86400;

    /**
     * Types of caching
     */
    public const int CACHE_FILE_ACCESS = 1;
    public const int CACHE_FILE = 2;
    public const int CACHE_ITEM = 4;
    public const int CACHE_MODULE_PARAMS = 8;

    public const int CACHE_ALL = self::CACHE_FILE_ACCESS | self::CACHE_FILE | self::CACHE_ITEM | self::CACHE_MODULE_PARAMS;

    /**
     * Enabled cache types
     */
    private static int $cacheTypes = self::CACHE_ALL;

    private const string CACHE_NAMESPACE_HASH_ALGO = 'xxh64';

    private ?string $cacheNamespace = null;

    /**
     * @var string working path
     */
    private static string $workingDirectory;

    /**
     * is not allowed to call from outside to prevent from creating multiple instances;
     * to use the singleton, you have to get the instance from Singleton::getInstance() instead
     */
    final private function __construct()
    {
        parent::__construct(null);
        self::$isAjax = Request::isAjax();
        self::$workingDirectory = getcwd();
        $this->context = new Input();
        //handles POST requests containing JSON data
        Input::processJsonPostRequest();
    }

    /**
     * Gets the instance via lazy initialization (created on first usage)
     *
     * @throws RuntimeException When the running app is not compatible with the requested Weblication type
     */
    public static function getInstance(): static
    {
        self::$Instance ??= new static;
        if (!(self::$Instance instanceof static))
            throw new RuntimeException("Incompatible app types can't use ".static::class.' already initialized a '.self::$Instance::class);
        return self::$Instance;
    }

    /**
     * @psalm-suppress PossiblyUnusedMethod
     * @noinspection PhpUnused
     */
    public static function hasInstance(): bool
    {
        return static::$Instance !== null;
    }

    /**
     * prevent the instance from being cloned (which would create a second instance of it)
     */
    private function __clone() {}

    /**
     * prevent from being unserialized (which would create a second instance of it)
     */
    public function __wakeup() {}

    /**
     * Changes the folder for the design templates (Html templates) and images.
     *
     * @param string $skin folder for frontend design (css, templates and images).
     */
    public function setSkin(string $skin): static
    {
        $this->skin = $skin;
        return $this;
    }

    /**
     * Liefert den Ordner (Namen) der aktuellen Designvorlagen und Bilder zurück.
     * (wird derzeit für die Bilder und Html Templates missbraucht)
     *
     * @return string Name des Designs (Skin)
     */
    public function getSkin(): string
    {
        return $this->skin;
    }

    /**
     * Gets a value from the context container
     */
    public function getContextValue(string $key, mixed $default = null): mixed
    {
        return $this->context->getVar($key, $default);
    }

    /**
     * Sets a value in the context container
     */
    public function setContextValue(string $key, mixed $value): static
    {
        $this->context->setVar($key, $value);
        return $this;
    }

    /**
     * Get translator
     */
    public function getTranslator(): Translator
    {
        return $this->translator;
    }

    /**
     * Set the translator instance
     */
    public function setTranslator(Translator $translator): static
    {
        $this->translator = $translator;
        return $this;
    }

    /**
     * Check if a translator is set
     */
    public function hasTranslator(): bool
    {
        return isset($this->translator);
    }

    /**
     * Get the character set
     */
    public function getCharset(): string
    {
        return $this->charset;
    }

    /**
     * Set charset for the Web Application
     *
     */
    public function setCharset(string $charset): static
    {
        header("Content-Type: text/html; charset=$charset");
        ini_set('default_charset', $charset);
        $this->charset = $charset;
        return $this;
    }

    /**
     * All kinds of formats. There are predefined ones: datetime, date, and time
     */
    public function setDefaultFormats(array $formats): static
    {
        $this->formats = array_merge($this->formats, $formats);
        return $this;
    }

    /**
     * Reads the saved format
     */
    public function getDefaultFormat(string $key): array|string
    {
        return $this->formats[$key] ?? '';
    }

    /**
     * Set an application id
     *
     * @psalm-suppress PossiblyUnusedMethod
     * @noinspection PhpUnused
     */
    public function setProgId(int $progId): static
    {
        $this->progId = $progId;
        return $this;
    }

    /**
     * Configure HTML output minification. Applied once in {@see self::render()} to the full
     * response body. AJAX responses are never minified.
     *
     * @param int $mode one of HtmlMinifier::MODE_OFF|HtmlMinifier::MODE_LEAN|HtmlMinifier::MODE_FULL
     * @param array $options forwarded to {@see HtmlMinifier::minify()}, e.g. ['remove_comments' => true]
     */
    public function setHtmlMinify(int $mode, array $options = []): static
    {
        $this->htmlMinify = $mode;
        $this->htmlMinifyOptions = $options;
        return $this;
    }

    /**
     * Current HTML minify mode.
     *
     * @psalm-suppress PossiblyUnusedMethod
     * @noinspection PhpUnused
     */
    public function getHtmlMinify(): int
    {
        return $this->htmlMinify;
    }

    /**
     * Get an application id (if set)
     *
     * @psalm-suppress PossiblyUnusedMethod
     * @noinspection PhpUnused
     */
    public function getProgId(): ?int
    {
        return $this->progId;
    }

    /**
     * Is this request an ajax call?
     */
    public static function isAjax(): bool
    {
        return self::$isAjax;
    }

    /**
     * Set the default schema /layout if the request loads none
     */
    public function setDefaultSchema(string $default = 'index'): static
    {
        $this->schema = $default;
        return $this;
    }

    /**
     * Returns the default scheme
     */
    public static function getDefaultSchema(): string
    {
        return self::getInstance()->schema;
    }

    /**
     * @param string $version application version
     */
    public function setVersion(string $version): static
    {
        if ($this->version !== $version) {
            $this->version = $version;
            $this->cacheNamespace = null;
        }
        return $this;
    }

    /**
     * @return string returns application version
     */
    public function getVersion(): string
    {
        return $this->version;
    }

    /**
     * Sets the main gui.
     */
    public function setMain(GUI_Module $GUI_Module): static
    {
        $this->Main = $GUI_Module;
        return $this;
    }

    /**
     * Liefert das Haupt-GUI (meistens das erste GUI, das im Startscript übergeben wurde).
     */
    public function getMain(): GUI_Module
    {
        return $this->Main;
    }

    public function getHead(): GUI_HeadData
    {
        return $this->getFrame()?->getHeadData() ?? new GUI_HeadData($this);
    }

    /**
     * Returns the main frame
     */
    public function getFrame(): ?GUI_CustomFrame
    {
        if (!$this->Frame && $this->hasFrame()) {
            assert($this->Main instanceof GUI_CustomFrame);
            $this->Frame = $this->Main;
        }
        return $this->Frame;
    }

    /**
     * Is there a frame?
     *
     * @return bool has GUI_CustomFrame
     */
    public function hasFrame(): bool
    {
        return isset($this->Main) && $this->Main instanceof GUI_CustomFrame;
    }

    /**
     * Sets a common skin folder
     *
     * @psalm-suppress PossiblyUnusedMethod
     * @noinspection PhpUnused
     */
    public function setCommonSkinFolder(string $skinName): static
    {
        $this->commonSkinFolder = $skinName;
        return $this;
    }

    /**
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function getCommonSkinFolder(): string
    {
        return $this->commonSkinFolder;
    }

    /**
     * @throws FileNotFoundException
     */
    public function getCommonSkinPath(string $additionalDir = '', bool $absolute = true): string
    {
        # Ordner Skins
        $folder_skins = addEndingSlash(PWD_TILL_SKINS).$this->getCommonSkinFolder();
        if ($absolute) {
            $folder_skins = addEndingSlash(self::$workingDirectory).$folder_skins;
        }
        $folder_language = $folder_skins.addEndingSlash($this->language);
        if ($additionalDir !== '') {
            $folder_skin_dir = addEndingSlash($folder_skins).$additionalDir;
            $folder_language_dir = addEndingSlash($folder_language).$additionalDir;
        } else {
            $folder_skin_dir = $folder_skins;
            $folder_language_dir = $folder_language;
        }

        if (is_dir($folder_language_dir)) {
            $path = $folder_language_dir;
        } elseif (is_dir($folder_skin_dir)) {
            $path = $folder_skin_dir;
        } else {
            throw new FileNotFoundException("Path '$folder_skin_dir' and '$folder_language_dir' in ".__METHOD__.'not found.');
        }

        return $path;
    }

    /**
     * Checks if skin exists
     */
    public function skin_exists(string $skin = ''): bool
    {
        $skin = addEndingSlash(($skin ?: $this->skin));
        $pathSkin = addEndingSlash(self::$workingDirectory).addEndingSlash(PWD_TILL_SKINS).$skin;
        return file_exists($pathSkin);
    }

    /**
     * Liefert einen Pfad zum Skin-Verzeichnis zurück. Wenn der Parameter $additionalDir gefüllt wird, wird er an das Skin-Verzeichnis dran gehängt.
     *
     * @param string $additionalDir Unterverzeichnis vom Skin-Verzeichnis
     * @throws FileNotFoundException
     * @psalm-suppress PossiblyUnusedMethod
     * @noinspection PhpUnused
     */
    public function getSkinPath(string $additionalDir = '', bool $absolute = true): string
    {
        $skin = addEndingSlash($this->skin);
        $language = addEndingSlash($this->language);

        # Ordner Skins
        $folder_skins = addEndingSlash(PWD_TILL_SKINS).$skin;
        if ($absolute) {
            $folder_skins = addEndingSlash(self::$workingDirectory).$folder_skins;
        }
        $folder_language = $folder_skins.$language;
        if ($additionalDir !== '') {
            $folder_skin_dir = addEndingSlash($folder_skins).$additionalDir;
            $folder_language_dir = addEndingSlash($folder_language).$additionalDir;
        } else {
            $folder_skin_dir = $folder_skins;
            $folder_language_dir = $folder_language;
        }

        if (is_dir($folder_language_dir)) {
            $path = $folder_language_dir;
        } elseif (is_dir($folder_skin_dir)) {
            $path = $folder_skin_dir;
        } else {
            throw new FileNotFoundException("Path '$folder_skin_dir' and '$folder_language_dir' in ".__METHOD__.' not found.');
        }

        return $path;
    }

    /**
     * List skins
     *
     * @return array skins
     * @psalm-suppress PossiblyUnusedMethod
     * @noinspection PhpUnused
     */
    public function getSkins(): array
    {
        // detect skins
        if (!($this->skins)) {
            $skinPath = self::$workingDirectory.'/'.PWD_TILL_SKINS;
            $skinDirs = readDirs($skinPath);
            $skins = [];
            foreach ($skinDirs as $iValue) {
                $skinName = basename($iValue);
                if ($skinName !== $this->getCommonSkinFolder()) {
                    $skins[] = $skinName;
                }
            }
            $this->skins = $skins;
        }
        return $this->skins;
    }

    /**
     * Searches the given image in a fixed directory skins folder structure.
     *
     * @param string $filename wanted image
     * @param string|array|null $skin Skin subfolder in PWD_TILL_SKINS. When an array is given the options are checked in order until a matching file is found or all options are exhausted. null will be replaced with the default skin, if an array does not contain a null the default skin is not checked.
     * @return string Filename or empty string in case of failure
     * @see PWD_TILL_SKINS
     * @throws FileNotFoundException
     */
    public function findImage(string $filename, string|array|null $skin = null): string
    {
        $skins = (array)($skin ?? [null]);
        foreach ($skins as $skinOption) {
            $skinFolder = addEndingSlash($skinOption ?? $this->skin);
            $language = addEndingSlash($this->language);
            $images = 'images/';# Ordner skins
            $folder_skins = addEndingSlash(PWD_TILL_SKINS) . $skinFolder;
            $folder_images = $folder_skins . $images;
            $folder_language = $folder_skins . addEndingSlash($language) . $images;// Language Ordner
            if (is_dir($folder_language) && file_exists($folder_language . $filename)) {
                return $folder_language . $filename;
            }// Images Ordner
            if (is_dir($folder_images) && file_exists($folder_images . $filename)) {
                return $folder_images . $filename;
            }
        }
        throw new FileNotFoundException("Image '$folder_images$filename' ".__METHOD__.' not found.');
    }

    /**
     * Does the project have a common skin folder?
     */
    public function hasCommonSkinFolder(?string $subFolder = null): bool
    {
        if (is_null($this->hasCommonSkinFolder)) {
            $this->hasCommonSkinFolder = [];
            $this->hasCommonSkinFolder[$this->commonSkinFolder]['__exists'] = is_dir(PWD_TILL_SKINS.'/'.$this->commonSkinFolder);
        }
        if ($subFolder !== null && $this->hasCommonSkinFolder[$this->commonSkinFolder]['__exists']) {
            if (!isset($this->hasCommonSkinFolder[$this->commonSkinFolder][$subFolder])) $this->hasCommonSkinFolder[$this->commonSkinFolder][$subFolder] = null;
            if (is_null($this->hasCommonSkinFolder[$this->commonSkinFolder][$subFolder])) {
                $this->hasCommonSkinFolder[$this->commonSkinFolder][$subFolder] = [];
                $this->hasCommonSkinFolder[$this->commonSkinFolder][$subFolder]['__exists'] =
                    is_dir(PWD_TILL_SKINS.'/'.$this->commonSkinFolder.'/'.$subFolder);
            }
            return $this->hasCommonSkinFolder[$this->commonSkinFolder][$subFolder]['__exists'] === true;
        }
        return $this->hasCommonSkinFolder[$this->commonSkinFolder]['__exists'] === true;
    }

    /**
     * Does the project have the skin?
     */
    public function hasSkinFolder(?string $subFolder = null, ?string $language = null, ?string $translated = null): bool
    {
        $skinFolder = PWD_TILL_SKINS;
        $skinName = $this->skin;
        if (!isset($this->hasSkinFolder[$skinName])) {
            $this->hasSkinFolder[$skinName] = [];
            $this->hasSkinFolder[$skinName]['__exists'] = is_dir("$skinFolder/$skinName");
        }
        if ($subFolder !== null && $this->hasSkinFolder[$skinName]['__exists']) {
            if (!isset($this->hasSkinFolder[$skinName][$subFolder])) {
                $this->hasSkinFolder[$skinName][$subFolder] = [];
                $this->hasSkinFolder[$skinName][$subFolder]['__exists'] = is_dir("$skinFolder/$skinName/$subFolder");
            }
            if (is_null($language) && is_null($translated)) {
                return $this->hasSkinFolder[$skinName][$subFolder]['__exists'] === true;
            }

            if ($this->hasSkinFolder[$skinName][$subFolder]['__exists']) {
                if (!isset($this->hasSkinFolder[$skinName][$subFolder][$language])) {
                    $this->hasSkinFolder[$skinName][$subFolder][$language] = [];
                    $this->hasSkinFolder[$skinName][$subFolder][$language]['__exists'] = is_dir("$skinFolder/$skinName/$subFolder/$language");
                }
                if (is_null($translated)) {
                    return $this->hasSkinFolder[$skinName][$subFolder][$language]['__exists'] === true;
                }

                if ($this->hasSkinFolder[$skinName][$subFolder][$language]['__exists']) {
                    if (!isset($this->hasSkinFolder[$skinName][$subFolder][$language][$translated])) {
                        $this->hasSkinFolder[$skinName][$subFolder][$language][$translated] = [];
                        $this->hasSkinFolder[$skinName][$subFolder][$language][$translated]['__exists'] =
                            is_dir("$skinFolder/$skinName/$subFolder/$language/$translated");
                    }
                    return $this->hasSkinFolder[$skinName][$subFolder][$language][$translated]['__exists'] === true;
                }
            }
        }

        return $this->hasSkinFolder[$skinName]['__exists'] === true;
    }

    /**
     * Sucht das übergebene Template in einer fest vorgegebenen Verzeichnisstruktur.
     * Zuerst beginnt die Suche im Ordner skins, als nächstes im "guis" Ordner. Wird der Parameter baseLib auf true gesetzt,
     * wird abschliessend noch in der baseLib gesucht.<br>
     * Reihenfolge: "<s>skin-translated+subdirTranslated</s>" (<b>common-skin-translated</b> common-skin skin-translated skin) GUIs-Projekt+ <i>(..?skins of
     * Projekt Common?..)</i> GUIs-Common+ ((..???..) GUIs base lib)
     *
     * @param string $filename Template Dateiname
     * @param string $classFolder Unterordner (guis/*) zur Klasse
     * @param boolean $baseLib Schau auch in die baseLib
     * @return string Bei Erfolg Pfad und Dateiname des gefundenen Templates. Im Fehlerfall ''.
     */
    public function findTemplate(string $filename, string $classFolder = '', bool $baseLib = false): string
    {
        $language = $this->language;
        $elementSubFolder = 'templates';
        $translate = (bool)Template::getTranslator();
        $memKey = "findTemplate.$this->skin.$language.$classFolder.$filename.$baseLib";
        if (($template = $this->getCachedItem($memKey, static::CACHE_FILE_ACCESS)) !== false) {
            return $template;
        }
        $template = $this->findBestElement($elementSubFolder, $filename, $language, $classFolder, $baseLib, false, $translate);
        if ($template) {
            $this->cacheItem($memKey, $template, static::CACHE_FILE_ACCESS);
            return $template;
        }

        $msg = "Template $filename in ".__METHOD__." not found!";
        if ($baseLib && !$this->getPoolServerSideRelativePath()) {
            // if nothing was found, we give a hint to uninformed users that the path has not been set.
            $msg .= ' You need to set the path to the pool with Weblication->setPoolRelativePath().';
        }
        throw new TemplateNotFoundException($msg);
    }

    /**
     * Sucht das übergebene StyleSheet in einer fest vorgegebenen Verzeichnisstruktur.
     * Zuerst im Ordner skins, als nächstes im guis Ordner.<br>
     * Reihenfolge: common-skin+ skin+ GUIs-Projekt+ (..? skins ?..) GUIs-Common+ (BaseLib xor Common-common-skin)
     *
     * @param string $filename StyleSheet Dateiname
     * @param string $classFolder Unterordner (guis/*) zur Klasse
     * @param boolean $baseLib Schau auch in die baseLib
     * @return string Bei Erfolg Pfad und Dateiname des gefunden StyleSheets. Im Fehlerfall ''.
     **@see Weblication::findTemplate()
     */
    public function findStyleSheet(string $filename, string $classFolder = '', bool $baseLib = false, bool $throws = true): string
    {
        $elementSubFolder = $this->cssFolder;
        $language = $this->language;
        $memKey = "findStyleSheet.$this->skin.$language.$classFolder.$elementSubFolder.$filename.$baseLib";
        if (($stylesheet = $this->getCachedItem($memKey, static::CACHE_FILE_ACCESS)) !== false) {
            return $stylesheet;
        }
        $stylesheet = $this->findBestElement($elementSubFolder, $filename, $language, $classFolder, $baseLib, true);
        if ($stylesheet) {
            if ($baseLib) {
                $stylesheet = strtr($stylesheet, [$this->getPoolServerSideRelativePath() => $this->getPoolClientSideRelativePath()]);
            }
            $this->cacheItem($memKey, $stylesheet, static::CACHE_FILE_ACCESS);
            return $stylesheet;
        }

        if ($throws)
            throw new FileNotFoundException("Requested StyleSheet '$filename' in ".__METHOD__." not found.");
        else {
            $this->cacheItem($memKey, '', static::CACHE_FILE_ACCESS);
        }
        return '';
    }

    public function findBestElement(
        string $elementSubFolder,
        string $filename,
        string $language,
        string $classFolder,
        bool $baseLib,
        bool $all,
        bool $translate = false,
    ): string {
        $places = [];
        //Getting list of Places to search
        if ($this->hasCommonSkinFolder($elementSubFolder)) //Project? -> Special common-skin
            $places[] = buildDirPath(PWD_TILL_SKINS, $this->commonSkinFolder, $elementSubFolder);
        if ($this->hasSkinFolder($elementSubFolder)) //Project? -> Skin
            $places[] = buildDirPath(PWD_TILL_SKINS, $this->skin, $elementSubFolder);
        $places[] = buildDirPath($elementSubFolder);
        if ($classFolder) {//Projects -> GUI
            //Path from Project root to the specific GUI folder
            $guiDirectory = buildDirPath(PWD_TILL_GUIS, $classFolder);
            //current Project
            $places[] = $guiDirectory;
            //common Project
            if (defined('DIR_COMMON_ROOT_REL')) {
                $places[] = $commonGuiDirectory = buildDirPath(DIR_COMMON_ROOT_REL, $guiDirectory);
                $places[] = buildDirPath($commonGuiDirectory, PWD_TILL_SKINS, $this->skin);
            }
            //POOL Library Project
            if ($baseLib)
                $places[] = buildDirPath($this->getPoolServerSideRelativePath(), $guiDirectory);
        }
        //Common-common-skin
        if (!$baseLib && defined('DIR_COMMON_ROOT_REL'))
            $places[] = buildDirPath(DIR_COMMON_ROOT_REL, PWD_TILL_SKINS, $this->commonSkinFolder, $elementSubFolder);
        $finds = [];
        //Searching
        foreach ($places as $place) {
            $file = buildFilePath($place, $filename);
            if (file_exists($file)) {
                $translatedFile = buildFilePath($place, $language, $filename);
                if (Template::isCacheTranslations() && file_exists($translatedFile)) {
                    // Language-specific Ordner
                    $finds[] = $translatedFile;
                } elseif ($translate && Template::isCacheTranslations()) {
                    //Create Translated file and put it in the language folder
                    $finds[] = Template::attemptFileTranslation($file, $language);
                } else {// generic Ordner
                    $finds[] = $file;
                }//end decision which file to pick
                if (!$all) break;//stop searching after first match
            }
        }
        //grab first element for now
        return reset($finds) ?: "";
    }

    /**
     * Sucht das übergebene JavaScript in einer fest vorgegebenen Verzeichnisstruktur.
     * Sucht im Ordner ./javascripts/ anschließend in ./guis/$classFolder/ und ggf. noch in /poolcommons/guis/$classFolder/.
     * Wird der dritte Parameter benutzt, wird ausgehend von /pool/ anstelle des aktuellen Arbeitsverzeichnisses gesucht.
     * JavaScripts aus der Hauptbibliothek können nicht überschrieben werden (ergibt auch keinen Sinn).
     *
     * @param string $filename JavaScript Dateiname
     * @param string $classFolder Unterordner (guis/*) zur Klasse
     * @param bool $clientSideRelativePath If true, the path to the JavaScript is relative to the client side. If false, the path is relative to the
     *     server side.
     * @return string If successful, the path and filename of the JavaScript found are returned. In case of error an empty string.
     */
    public function findJavaScript(
        string $filename,
        string $classFolder = '',
        bool $baseLib = false,
        bool $throws = true,
        bool $clientSideRelativePath = true,
    ): string {
        //memcache
        $memKey = "findJavaScript.$classFolder.$filename.$baseLib.$clientSideRelativePath";
        if (($javaScriptFile = $this->getCachedItem($memKey, static::CACHE_FILE_ACCESS)) !== false) return $javaScriptFile;
        //cache-miss
        $relativeProjectPaths = [];
        //Ordner BaseLib -> look in POOL instead
        $relativeProjectPaths[] = $baseLib ? [$this->poolServerSideRelativePath, $this->poolClientSideRelativePath] : ['', ''];
        if (defined('DIR_COMMON_ROOT_REL')) {
            $relativeProjectPaths[] = [DIR_COMMON_ROOT_REL, DIR_COMMON_ROOT_REL];
        }
        $subDirs = [PWD_TILL_JS, buildDirPath(PWD_TILL_GUIS, $classFolder)];
        foreach ($relativeProjectPaths as [$project, $projectClientSide]) {
            foreach ($subDirs as $subDir) {
                $javaScriptFile = buildFilePath($project, $subDir, $filename);
                $javaScriptFileClientSide = buildFilePath($projectClientSide, $subDir, $filename);
                if (!file_exists($javaScriptFile)) continue;
                $javaScriptFile = $clientSideRelativePath ? $javaScriptFileClientSide : $javaScriptFile;
                $this->cacheItem($memKey, $javaScriptFile, static::CACHE_FILE_ACCESS);
                return $javaScriptFile;
            }
        }
        //premium error handling @todo replace
        if ($throws)
            throw new FileNotFoundException("Requested JavaScript '$filename' in ".__METHOD__." not found.");
        else {
            $this->cacheItem($memKey, '', static::CACHE_FILE_ACCESS);
        }
        return '';
    }

    public function setPoolRelativePath(string $clientSidePath, string $serverSidePath): static
    {
        $this->poolClientSideRelativePath = $clientSidePath;
        $this->poolServerSideRelativePath = $serverSidePath;
        return $this;
    }

    /**
     * Client-side relative path to the pool root directory
     */
    public function getPoolClientSideRelativePath(string $subDir = ''): string
    {
        return $this->poolClientSideRelativePath.($subDir ? '/' : '').$subDir;
    }

    /**
     * Server-side relative path to the pool root directory
     */
    public function getPoolServerSideRelativePath(string $subDir = ''): string
    {
        return $this->poolServerSideRelativePath.($subDir ? '/' : '').$subDir;
    }

    /**
     * Transforms the PATH_INFO into an Input object.
     */
    protected function transformPathInfo(): Input
    {
        $input = new Input();
        if ($pathInfo = Request::pathInfo()) {
            $pathInfo = trim($pathInfo, '/');
            $segments = explode('/', $pathInfo);
            $count = count($segments);

            for ($i = 0; $i < $count; $i += 2) {
                $name = $segments[$i];
                $value = $segments[$i + 1] ?? null;
                $valueDecoded = $value !== null ? rawurldecode($value) : null;// decode once after servers decode
                $input->setVar($name, $valueDecoded);
            }
        }
        return $input;
    }

    /**
     * Redirect to schema
     */
    public function redirect(string $schema, bool $preserveQuery = false, string $path = '', array $query = []): never
    {
        $url = new Url($preserveQuery);
        $url->setParam(self::REQUEST_PARAM_SCHEMA, $schema);
        if ($path) $url->setScriptPath($path);
        if ($query) $url->setParams($query);
        $url->redirect();
    }

    /**
     * Initializes the settings for the application and sets up the translators.
     *
     * @param array $settings configuration parameters:
     *   application.name
     *   application.title
     *   application.charset
     *   application.locale
     *   application.version
     *   application.htmlMinify - sets the minify mode (HtmlMinifier::MODE_OFF, MODE_LEAN, MODE_FULL)
     *   application.htmlMinifyOptions - array of options for the minifier
     *   application.launchModule - sets the main module that is launched
     *   application.ajaxPayloadRecordDir - directory where opt-in AJAX payload request/response JSON files are written
     *   application.session.className - overrides default session class
     *   application.languages - array of languages
     *   application.translator Instance of Translator
     *   application.translatorResource Instance of TranslationProviderFactory
     *   application.translatorResourceDir Directory where translation files are stored
     * @throws Exception
     */
    public function setup(array $settings = []): static
    {
        $this->initializeSettings($settings);
        $this->initializePoolRelativePath();
        $this->setupTranslator($settings);
        return $this;
    }

    /**
     * Initializes the settings of the application.
     */
    protected function initializeSettings(array $settings): void
    {
        if ($this->isInitialized) return;

        if (!defined('IS_DEVELOP')) {
            define('IS_DEVELOP', false);
        }

        if (!defined('IS_STAGING')) {
            define('IS_STAGING', false);
        }

        if (!defined('IS_PRODUCTION')) {
            define('IS_PRODUCTION', !IS_DEVELOP && !IS_STAGING);
        }

        if (!defined('IS_TESTSERVER')) {
            define('IS_TESTSERVER', IS_DEVELOP || IS_STAGING);
        }

        $this->setupMemory($settings['memcached.servers'] ?? '', $settings['memcached.ttl'] ?? self::CACHE_TTL);

        // set well-known setting
        $this->setName($settings['application.name'] ?? $this->getName());
        $this->setTitle($settings['application.title'] ?? $this->getTitle());
        $this->setCharset($settings['application.charset'] ?? $this->getCharset());
        $this->setLaunchModule($settings['application.launchModule'] ?? $this->getLaunchModule());
        $this->setVersion($settings['application.version'] ?? $this->getVersion());
        $this->setAjaxPayloadRecordDir($settings['application.ajaxPayloadRecordDir'] ?? $this->getAjaxPayloadRecordDir());

        // HTML Minifier Settings
        if (isset($settings['application.htmlMinify'])) {
            $this->setHtmlMinify((int)$settings['application.htmlMinify'], $settings['application.htmlMinifyOptions'] ?? []);
        }

        $this->isInitialized = true;
    }

    /**
     * Initializes the relative POOL path after settings and the final application
     * version are known. This method uses cacheItem()/getCachedItem(), whose keys
     * include the cache namespace. The namespace depends on the app name, version,
     * working directory, and deployed root paths, so this must run before translator,
     * template, or asset setup performs further cached lookups.
     */
    protected function initializePoolRelativePath(): void
    {
        // determine the relative client und server path from the application to the pool
        if (\pool\IS_CLI) return;
        $poolRelativePath = $this->getCachedItem('poolRelativePath') ?: makeRelativePathsFrom(null, DIR_POOL_ROOT); // try to find the pool
        $poolRelativePath['clientside'] = defined('DIR_RELATIVE_DOCUMENT_ROOT') ? DIR_RELATIVE_DOCUMENT_ROOT.'/'.basename(DIR_POOL_ROOT) : $poolRelativePath['clientside'];
        $this->setPoolRelativePath($poolRelativePath['clientside'], $poolRelativePath['serverside']);
        $this->cacheItem('poolRelativePath', $poolRelativePath);
    }

    /**
     * Starts a PHP Session via session_start().
     * We use standard PHP sessions.
     *
     * @param string $session_name Name of the session (default: WebAppSID)
     * @param bool $useTransSID Transparent Session ID (default: false)
     * @param bool $useCookies Use cookies (default: true)
     * @param bool $useOnlyCookies Use only cookies (default: true) – always enabled from PHP 8.4 for security reasons
     * @param bool $autoClose If true, session is opened and closed around each write (no locking during runtime)
     * @param string $sessionClassName Session class to instantiate (must extend base Session class)
     * @throws SessionDisabledException
     * @throws RuntimeException
     */
    public function startPHPSession(
        string $session_name = 'WebAppSID',
        bool $useTransSID = false,
        bool $useCookies = true,
        bool $useOnlyCookies = true,
        bool $autoClose = true,
        string $sessionClassName = Session::class,
    ): static {
        switch ($sessionStatus = session_status()) {
            case PHP_SESSION_DISABLED:
                throw new SessionDisabledException();

            case PHP_SESSION_NONE:
                // setting ini is only possible if the session is not started yet
                $sessionConfig = [
                    'session.name' => $session_name,
                    'session.use_trans_sid' => $useTransSID,
                    'session.use_cookies' => $useCookies,
                    'session.use_only_cookies' => (PHP_VERSION_ID < 80400) ? $useOnlyCookies : true,
                ];
                foreach ($sessionConfig as $option => $value) {
                    $current = ini_get($option);
                    $expected = is_bool($value) ? ($value ? '1' : '0') : (string)$value;
                    if ($current !== $expected) ini_set($option, $expected);
                }
                break;

            case PHP_SESSION_ACTIVE:
                // session is already started
                break;

            default:
                throw new RuntimeException("Got undocumented session status $sessionStatus");
        }

        // Check if session class is valid
        if ($sessionClassName !== Session::class && !is_subclass_of($sessionClassName, Session::class)) {
            throw new InvalidArgumentException('Session class must be instance of '.Session::class);
        }
        $this->Session ??= new $sessionClassName($autoClose);
        return $this;
    }

    public function regenerateSession(array $stickySessionValues, ...$sessionValues): void
    {
        $this->Session->setData(
            array_intersect_key($this->Session->getData(), array_flip($stickySessionValues)) + ((
            $sessionValues && array_is_list($sessionValues) ? $sessionValues[0] : $sessionValues) ?? []),
        );//user may pass [key => value, ...] which becomes [[...]]
        $this->Session->start();
        $this->Session->regenerate_id();
        $this->Session->write_close();
    }

    /**
     * Set page title
     */
    public function setTitle(string $title): static
    {
        $this->title = $title;
        return $this;
    }

    /**
     * Returns page title
     */
    public function getTitle(): string
    {
        return $this->title;
    }

    public function setAjaxPayloadRecordDir(string $ajaxPayloadRecordDir): static
    {
        $this->ajaxPayloadRecordDir = $ajaxPayloadRecordDir;
        return $this;
    }

    public function getAjaxPayloadRecordDir(): string
    {
        return $this->ajaxPayloadRecordDir;
    }

    public function deferAfterResponse(Closure $callback): void
    {
        $this->afterResponseCallbacks[] = $callback;
        $this->registerShutdownHandler();
    }

    public function runDeferredAfterResponseCallbacks(): void
    {
        if ($this->afterResponseCallbacks === []) {
            return;
        }

        $callbacks = $this->afterResponseCallbacks;
        $this->afterResponseCallbacks = [];

        $this->finishResponse();

        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $exception) {
                Log::error('deferAfterResponse callback failed: '.$exception->getMessage(), ['exception' => $exception::class]);
            }
        }
    }

    private function registerShutdownHandler(): void
    {
        if ($this->shutdownHandlerRegistered) {
            return;
        }

        register_shutdown_function($this->runShutdownHandler(...));
        $this->shutdownHandlerRegistered = true;
    }

    private function runShutdownHandler(): void
    {
        $this->printPageSpeedMeasurement();
        $this->runDeferredAfterResponseCallbacks();
    }

    private function finishResponse(): void
    {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
            return;
        }

        if (!\pool\IS_CLI) {
            while (ob_get_level() > 0) {
                if (!@ob_end_flush()) {
                    break;
                }
            }
        }
        @flush();
    }

    /**
     * Returns requested ajax module
     */
    public static function getRequestedAjaxModule(): string
    {
        $module = $_REQUEST[self::REQUEST_PARAM_MODULE] ?? '';
        return is_string($module) ? $module : '';
    }

    /**
     * Return the requested ajax method
     */
    public static function getRequestedAjaxMethod(): string
    {
        $method = $_REQUEST[self::REQUEST_PARAM_METHOD] ?? '';
        return is_string($method) ? $method : '';
    }

    /**
     * Sets the locale for this Weblication instance
     * This defines the application-level locale used by POOL (e.g., for translation, formatting, etc.).
     * Optionally, the process-level locale (libc / ICU) can also be synchronized.
     * Note:
     * - Since PHP 8.0, number and string functions have been locale-independent.
     * ⚠ Both `setlocale()` and `Locale::setDefault()` modify global process state.
     *     Under PHP-FPM these changes persist per worker until it is recycled.
     *     Therefore, synchronization should only occur once per request, if at all.
     *
     * @see https://php.watch/versions/8.0/float-to-string-locale-independent
     * @see https://wiki.php.net/rfc/strtolower-ascii
     */
    public function setLocale(string $locale, bool $synchronize = true, ?int $category = LC_ALL, string ...$rest): static
    {
        // Set the application-level (POOL) locale property
        $this->locale = $locale;

        // Synchronize C-library locale and intl default locale (only if requested)
        if ($synchronize) {
            // Set POSIX / libc locale for the current process
            setlocale($category, $locale, ...$rest);
            //  Set ICU default locale (intl extension, if available)
            if (class_exists(Locale::class)) {
                Locale::setDefault($locale);
            }
        }
        return $this;
    }

    /**
     * Returns the determined locale (of the browser) if it has not been overwritten. Format: [language[_region][.charset][@modifier]]
     *
     * @see Weblication::setLocale()
     * @see Translator::getPrimaryLocale()
     */
    public function getLocale(int $type = self::LOCALE_UNCHANGED): string
    {
        if ($this->locale === '') {
            $locale = $this->getTranslator()->getPrimaryLocale();
            $this->setLocale($locale !== '' ? $locale : $this->defaultLocale);
        }

        if ($type === self::LOCALE_UNCHANGED) {
            return $this->locale;
        }

        $locale = $this->locale;

        // with region
        if ($type & self::LOCALE_FORCE_REGION && !(str_contains($locale, '_') || str_contains($locale, '-'))) {
            $locale = Language::getBestLocale($locale, $this->defaultLocale);
        }
        // with charset
        if ($type & self::LOCALE_FORCE_CHARSET && $this->charset && !str_contains($locale, '.')) {
            $locale = "$locale.$this->charset";
        }
        // without charset
        if ($type & self::LOCALE_WITHOUT_CHARSET && ($pos = strrpos($locale, '.')) !== false) {
            $locale = substr($locale, 0, $pos);
        }
        return $locale;
    }

    /**
     * Sets the language for the Page. It's used for html templates and images
     *
     * @param string $lang Country Code
     */
    public function setLanguage(string $lang): static
    {
        $this->language = $lang;
        return $this;
    }

    /**
     * Returns the primary language based on the set locale
     *
     * @return string language code
     */
    public function getLanguage(): string
    {
        if (!$this->language) {
            $this->setLanguage(Locale::getPrimaryLanguage($this->getLocale(self::LOCALE_FORCE_REGION)));
        }
        return $this->language;
    }

    /**
     * Returns cookie for this application
     */
    public function getCookie(): Cookie
    {
        if (!$this->Cookie) {
            $this->Cookie = new Cookie();
        }
        return $this->Cookie;
    }

    public function setLaunchModule(string $launchModule): static
    {
        $this->launchModule = $launchModule;
        return $this;
    }

    /**
     * Returns module that should be launched
     */
    public function getLaunchModule(): string
    {
        $requestedModule = $_GET[self::REQUEST_PARAM_MODULE] ?? $this->launchModule;
        return is_string($requestedModule) ? $requestedModule : '';
    }

    /**
     * Render application
     *
     * @throws ModulNotFoundException
     * @throws Exception
     */
    public function render(): static
    {
        if ($this->run($this->getLaunchModule())) {
            $html = $this->Main->render();
            if ($this->htmlMinify !== HtmlMinifier::MODE_OFF && !self::$isAjax) {
                $html = HtmlMinifier::minify($html, $this->htmlMinify, $this->htmlMinifyOptions);
            }
            echo $html;
        }

        $measurePageSpeed = IS_DEVELOP || ((int)($_REQUEST['measurePageSpeed'] ?? 0));
        if ($measurePageSpeed && defined('POOL_START')) {
            $this->measurePageSpeed();
        }
        return $this;
    }

    /**
     * Creates the first GUI_Module in the chain (the page title is filled with the project name).
     *
     * @param string $className GUI_Module (Standard-Wert: GUI_CustomFrame)
     * @throws ModulNotFoundException|Exception
     */
    public function run(string $className = GUI_CustomFrame::class): static
    {
        // An application name is required. For example, the application name is used for creating directories in the data folder.
        if ($this->getName() === '') {
            throw new InvalidArgumentException('The application name must be defined.');
        }

        // Preserving internal parameters across requests requires Memcached.
        $params = '';
        if (self::$isAjax) {
            $key = $this->getModuleParamsCacheKey($className, $_GET['moduleName'] ?? '');
            $params = $this->getCachedItem($key, self::CACHE_MODULE_PARAMS) ?: '';
        }

        $mainGUI = GUI_Module::createGUIModule($className, $this, params: $params, search: false);
        //maybe an Ajax Call could run here and return its result
        $this->setMain($mainGUI);

        $mainGUI->searchGUIsInPreloadedContent();

        if ($this->hasFrame()) {
            $htmlHead = $this->getFrame()->getHeadData();
            $htmlHead->setTitle($this->title);
            if ($this->charset) $htmlHead->setCharset($this->charset);
        }
        return $this;
    }

    /**
     * Identifies template module parameters within the current schema.
     */
    public function getModuleParamsCacheKey(string $className, string $moduleName): string
    {
        $schema = ($_GET[self::REQUEST_PARAM_SCHEMA] ?? '') ?: $this->getDefaultSchema();
        return "$schema:$className:$moduleName";
    }

    /**
     * Creates an array with references to the variadic default values for ajax results
     *
     * @return array<int|string, mixed>
     */
    public static function &makeResultArray(...$defaults): array
    {
        $result = [];
        $references = [&$result];
        foreach ($defaults as $key => $value) {
            $result[$key] ??= $value;
            $references[] = &$result[$key];
        }
        return $references;
    }

    /**
     * Returns the current timezone
     */
    public function getTimezone(): string
    {
        return date_default_timezone_get();
    }

    public function isXdebugEnabled(): bool
    {
        if ($this->xdebug === null) {
            $this->xdebug = extension_loaded('xdebug');
        }
        return $this->xdebug;
    }

    /**
     * Measure page speed and print it in the footer
     *
     * @todo ajax requests?
     */
    public function measurePageSpeed(): void
    {
        $this->pageSpeedMeasurementScheduled = true;
        $this->registerShutdownHandler();
    }

    private function printPageSpeedMeasurement(): void
    {
        if (!$this->pageSpeedMeasurementScheduled) {
            return;
        }
        $this->pageSpeedMeasurementScheduled = false;

        // print only when html content type is set
        if (!hasHtmlContentType()) {
            return;
        }

        $timeSpent = microtime(true) - POOL_START;
        $htmlStartTags = $htmlCloseTags = '';
        if (\pool\IS_CLI) {
            $what = 'Script';
        } else {
            $what = 'Page';
            $color = $timeSpent > 0.2 ? 'danger' : 'success';
            $htmlStartTags = "<footer class=\"container-fluid text-center\"><p class=\"fw-bold text-$color\">";
            $htmlCloseTags = '</p></footer>';
        }
        echo "$htmlStartTags$what was generated in $timeSpent sec.$htmlCloseTags";
    }

    /**
     * Terminates Ajax requests with a caller-defined error
     */
    public function denyAJAX_Request(string $messageKey, ?string $defaultMessage, int $response_code, string $errorType): never
    {
        if (Request::hasBasicAuth()) header('WWW-Authenticate: Basic realm="Restricted Area"');
        header('Content-Type: application/json', true, $response_code);
        $message = $this->getTranslator()->getTranslation($messageKey, $defaultMessage);
        $return = [
            'success' => false,
            'error' => [
                'type' => $errorType,
                'message' => $message,
            ],
        ];
        die(json_encode($return));
    }

    public function logout(): void
    {
        // reset the session
        $this->Session->destroy();
        //header('Location: /logout', true, 302);
        //exit;
    }

    /**
     * Set up AppTranslator and TemplateTranslator
     *
     * @throws Exception
     */
    public function setupTranslator(array $settings): static
    {
        // setup AppTranslator
        $defaultLocale = $settings['application.locale'] ?? $this->defaultLocale;
        $AppTranslator = $settings['application.translator'] ?? null;
        $TranslatorResource = $settings['application.translatorResource'] ?? null;
        $translatorResourceDir = $settings['application.translatorResourceDir'] ?? '';
        if (!$AppTranslator instanceof Translator)
            $AppTranslator = new Translator();
        if (!$TranslatorResource instanceof TranslationProviderFactory) {
            if ($translatorResourceDir)// make a ressource from a given file
                $TranslatorResource = TranslationProviderFactory_ResourceFile::create($translatorResourceDir);
            elseif (count($AppTranslator->getTranslationResources()) > 0)// Translator is already loaded
                $TranslatorResource = null;
            else  // add Fallback or throw
                $TranslatorResource = TranslationProviderFactory_nop::create();
        }
        if ($TranslatorResource !== null)
            $AppTranslator->addTranslationResource($TranslatorResource);
        // Setup Languages (for Application)
        $AppLanguages = $settings['application.languages'] ?? null;
        // Get defaults from browser
        $AppLanguages ??= $AppTranslator->parseLangHeader(false, $defaultLocale);
        // Try to load the required languages
        $AppTranslator->swapLangList($AppLanguages, true);
        $this->setTranslator($AppTranslator);

        // setup TemplateTranslator
        $translatorStaticResourceDir = $settings['application.translatorStaticResourceDir'] ?? '';
        if ($translatorStaticResourceDir) {
            $staticResource = TranslationProviderFactory_ResourceFile::create($translatorStaticResourceDir);
            $TemplateTranslator = new Translator($staticResource);
            // Try to load the required languages
            $TemplateTranslator->swapLangList($AppLanguages, true);
            Template::setTranslator($TemplateTranslator);
        }
        return $this;
    }

    /**
     * Generate a cache key
     */
    private function generateCacheKey(string $key, int $topic): string
    {
        return "$topic:{$this->getName()}:{$this->getCacheNamespace()}:$key";
    }

    /**
     * Returns the release-aware cache namespace used to isolate cached values between deployments.
     */
    private function getCacheNamespace(): string
    {
        if ($this->cacheNamespace !== null) return $this->cacheNamespace;

        clearstatcache(true);
        $state = [$this->getVersion()];
        $dirCommonRoot = defined('DIR_COMMON_ROOT') ? DIR_COMMON_ROOT : '';
        foreach ([self::$workingDirectory, DIR_APP_ROOT, DIR_POOL_ROOT, $dirCommonRoot] as $path) {
            $state[] = realpath($path) ?: $path;
        }

        return $this->cacheNamespace = hash(self::CACHE_NAMESPACE_HASH_ALGO, implode("\0", $state));
    }

    /**
     * Check if memory is available
     */
    private function isMemoryAvailable(): bool
    {
        return $this->memory !== null && $this->memory->isAvailable();
    }

    /**
     * @param string $servers memcached servers e.g. localhost:11211
     * @param int $expiration cache TTL in seconds
     */
    private function setupMemory(string $servers, int $expiration): void
    {
        if (!extension_loaded('memcached')) {
            if ($servers) throw new RuntimeException('Memcached extension is not loaded. Please install the memcached extension.');
            return;
        }

        $this->memory ??= Memory::getInstance($servers);
        $this->memory->setDefaultExpiration($expiration);
    }

    /**
     * Cache an item if memory is available
     *
     * @param int $topic A single cache type
     * @psalm-suppress UnusedReturnValue
     */
    public function cacheItem(string $key, mixed $item, int $topic = self::CACHE_ITEM): bool
    {
        if (!(self::$cacheTypes & $topic)) return false;
        if (!$this->isMemoryAvailable()) return false;
        $memKey = $this->generateCacheKey($key, $topic);
        return $this->memory->setValue($memKey, $item);
    }

    /**
     * Returns the cached item or false if the item was not found or memory is not available
     *
     * @param int $topic A single cache type
     */
    public function getCachedItem(string $key, int $topic = self::CACHE_ITEM): mixed
    {
        if (!(self::$cacheTypes & $topic)) return false;
        if (!$this->isMemoryAvailable()) return false;
        $memKey = $this->generateCacheKey($key, $topic);
        return $this->memory->get($memKey);
    }

    public static function getCoreRequestParameters(): array
    {
        return [
            Weblication::REQUEST_PARAM_SCHEMA,
            Weblication::REQUEST_PARAM_MODULE,
            Weblication::REQUEST_PARAM_METHOD,
        ];
    }

    /**
     * Enables or disables the selected cache types.
     *
     * @param int $types Cache types combined with bitwise OR
     */
    public static function caching(bool $enable = true, int $types = self::CACHE_ALL): void
    {
        if ($enable) {
            self::$cacheTypes |= $types;
        } else {
            self::$cacheTypes &= ~$types;
        }
    }
}
