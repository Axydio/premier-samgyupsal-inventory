<?php
declare(strict_types=1);

namespace App\Services;

/** Minimal REST router: pattern matching with {params}, per-route access level. */
final class Router
{
    /** @var list<array{string,string,array{class-string,string},string}> */
    private array $routes = [];

    /** @param array{class-string,string} $handler  @param 'public'|'auth'|'owner' $access */
    public function add(string $method, string $pattern, array $handler, string $access = 'auth'): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '/?$#';
        $this->routes[] = [$method, $regex, $handler, $access];
    }

    /** @return array{handler:array{class-string,string},access:string,params:array<string,string>}|null */
    public function match(string $method, string $path, bool &$pathExists): ?array
    {
        $pathExists = false;
        foreach ($this->routes as [$m, $regex, $handler, $access]) {
            if (preg_match($regex, $path, $matches)) {
                $pathExists = true;
                if ($m === $method) {
                    $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
                    return ['handler' => $handler, 'access' => $access, 'params' => $params];
                }
            }
        }
        return null;
    }
}
