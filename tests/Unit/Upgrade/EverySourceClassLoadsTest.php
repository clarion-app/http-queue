<?php

namespace ClarionApp\HttpQueue\Tests\Unit\Upgrade;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every PHP file under src/ loads, on the framework line the tests run on,
 * as the class its path names (PSR-4, ClarionApp\HttpQueue\ => src/). A
 * method whose signature no longer matches the framework class or interface
 * it overrides or implements is a fatal error when its class loads, whether
 * or not a test uses that class, so each file is loaded in its own PHP
 * process, with deprecations left out, and must end with exit 0 and nothing
 * on stderr.
 *
 * Files are found by name only. Every file in src/ declares one named
 * class; there are no migrations or route files in this package. A file
 * that is not under a PSR-4 class name would fail here so it gets decided
 * by hand.
 *
 * Also: the __construct(), handle() and __invoke() parameters over every
 * src/ class that are typed with a class or interface and have a default
 * value, computed by reflection. The framework's container treats such
 * defaults differently on later lines; the decided list for this package
 * is empty.
 */
class EverySourceClassLoadsTest extends TestCase
{
    private const NAMESPACE = 'ClarionApp\\HttpQueue\\';

    private const LOADER = <<<'PHP'
        require $argv[1];
        $class = $argv[2];
        $loaded = class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class);
        fwrite(STDOUT, $loaded ? 'loaded' : 'missing');
        PHP;

    private static function packageRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return array<string, string> relative path => class */
    private static function sourceClasses(): array
    {
        $root = self::packageRoot().'/src';
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($root) + 1);
            $classes['src/'.$relative] = self::NAMESPACE.str_replace('/', '\\', substr($relative, 0, -4));
        }
        ksort($classes);

        return $classes;
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function sourceFiles(): array
    {
        $sets = [];
        foreach (self::sourceClasses() as $relative => $class) {
            $sets[$relative] = [$relative, $class];
        }

        return $sets;
    }

    #[Test]
    public function src_holds_the_six_known_files(): void
    {
        $this->assertSame([
            'src/HandleHttpResponse.php',
            'src/HandleHttpStreamResponse.php',
            'src/HttpQueueServiceProvider.php',
            'src/HttpRequest.php',
            'src/Jobs/SendHttpRequest.php',
            'src/Jobs/SendHttpStreamRequest.php',
        ], array_keys(self::sourceClasses()), 'a new file under src/ is added to this inventory once it is decided how it loads');
    }

    #[Test]
    #[DataProvider('sourceFiles')]
    public function the_file_loads_as_the_class_it_is_named_after_in_its_own_process(string $relative, string $class): void
    {
        [$exit, $stdout, $stderr] = self::loadInChild($class);

        $this->assertSame('', trim($stderr), "{$relative} loads with nothing on stderr");
        $this->assertSame(0, $exit, "{$relative} loads with exit 0");
        $this->assertSame('loaded', $stdout, "{$relative} declares {$class}");
    }

    #[Test]
    public function no_constructor_handle_or_invoke_parameter_has_a_class_typed_default(): void
    {
        // Reflection loads the classes into this process, where a fatal
        // error would end the whole run, so only once each has loaded in a
        // child of its own.
        $unloadable = [];
        foreach (self::sourceClasses() as $relative => $class) {
            [$exit, $stdout, $stderr] = self::loadInChild($class);
            if ($exit !== 0 || $stdout !== 'loaded' || trim($stderr) !== '') {
                $unloadable[] = $relative;
            }
        }
        $this->assertSame([], $unloadable, 'every src/ file loads in a child process first (see its own data set)');

        $found = [];
        foreach (self::sourceClasses() as $class) {
            $reflection = new \ReflectionClass($class);
            foreach (['__construct', 'handle', '__invoke'] as $name) {
                if (!$reflection->hasMethod($name)) {
                    continue;
                }
                $method = $reflection->getMethod($name);
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                foreach ($method->getParameters() as $parameter) {
                    if (!$parameter->isDefaultValueAvailable() || !self::hasClassType($parameter->getType())) {
                        continue;
                    }
                    $found[] = "{$class}::{$name}() \${$parameter->getName()}";
                }
            }
        }

        $this->assertSame([], $found);
    }

    /**
     * Loads one class in a child PHP process with deprecations left out.
     *
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private static function loadInChild(string $class): array
    {
        $reporting = E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED;
        $command = [
            PHP_BINARY,
            '-d', 'error_reporting='.$reporting,
            '-d', 'display_errors=stderr',
            '-d', 'log_errors=0',
            '-r', self::LOADER,
            self::packageRoot().'/vendor/autoload.php',
            $class,
        ];

        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::packageRoot());
        if (!is_resource($process)) {
            return [-1, '', 'the child process could not be started'];
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    private static function hasClassType(?\ReflectionType $type): bool
    {
        if ($type instanceof \ReflectionNamedType) {
            return !$type->isBuiltin();
        }
        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            foreach ($type->getTypes() as $inner) {
                if (self::hasClassType($inner)) {
                    return true;
                }
            }
        }

        return false;
    }
}
