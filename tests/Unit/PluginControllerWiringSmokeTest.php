<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Teste regressivo de DI/Wiring (Smoke): valida que toda chamada `new <Controller>(...)`
 * nos arquivos `Plugin.php` dos plugins Ring 3 usa apenas parâmetros nomeados válidos,
 * sem duplicidade e respeitando os construtores reais via Reflection.
 */
final class PluginControllerWiringSmokeTest extends TestCase
{
    public function testPluginControllerFactoriesUseValidUniqueNamedParameters(): void
    {
        $root = dirname(__DIR__, 2);
        $targets = [
            [
                'plugin_file' => $root . '/src/Plugins/domain_drop/Plugin.php',
                'controllers' => [
                    'DomainSystem\\Plugins\\domain_drop\\Controllers\\DropshipAdminController',
                    'DomainSystem\\Plugins\\domain_drop\\Controllers\\DropshipFrontController',
                ],
            ],
            [
                'plugin_file' => $root . '/src/Plugins/commerce/Plugin.php',
                'controllers' => [
                    'DomainSystem\\Plugins\\commerce\\Controllers\\CheckoutController',
                    'DomainSystem\\Plugins\\commerce\\Controllers\\WebhookController',
                    'DomainSystem\\Plugins\\commerce\\Controllers\\OrdersAdminController',
                    'DomainSystem\\Plugins\\commerce\\Controllers\\CartController',
                ],
            ],
            [
                'plugin_file' => $root . '/src/Plugins/domain_mcp/Plugin.php',
                'controllers' => [
                    'DomainSystem\\Plugins\\domain_mcp\\Controllers\\McpEndpointController',
                    'DomainSystem\\Plugins\\domain_mcp\\Controllers\\McpAdminController',
                ],
            ],
            [
                'plugin_file' => $root . '/src/Plugins/domain_blog/Plugin.php',
                'controllers' => [
                    'DomainSystem\\Plugins\\domain_blog\\Controllers\\BlogAdminController',
                    'DomainSystem\\Plugins\\domain_blog\\Controllers\\BlogFrontController',
                ],
            ],
            [
                'plugin_file' => $root . '/src/Plugins/domain_media/Plugin.php',
                'controllers' => [
                    'DomainSystem\\Plugins\\domain_media\\Controllers\\MediaProxyController',
                    'DomainSystem\\Plugins\\domain_media\\Controllers\\MediaAdminController',
                ],
            ],
        ];

        $checkedFactories = 0;

        foreach ($targets as $entry) {
            if (!is_file($entry['plugin_file'])) {
                continue;
            }
            $source = (string)file_get_contents($entry['plugin_file']);
            $tokens = token_get_all($source);

            foreach ($entry['controllers'] as $fqcn) {
                if (!class_exists($fqcn)) {
                    continue;
                }
                $ref = new ReflectionClass($fqcn);
                $ctor = $ref->getConstructor();
                if ($ctor === null) {
                    continue;
                }

                $validParams = [];
                foreach ($ctor->getParameters() as $param) {
                    $validParams[$param->getName()] = true;
                }

                $shortName = $ref->getShortName();
                $calls = $this->extractNamedArgsForConstructorCalls($tokens, $shortName);
                foreach ($calls as $argNames) {
                    $checkedFactories++;
                    $seen = [];
                    foreach ($argNames as $argName) {
                        $this->assertArrayHasKey(
                            $argName,
                            $validParams,
                            sprintf(
                                'Parâmetro nomeado inexistente "$%s" em new %s(...) dentro de %s',
                                $argName,
                                $shortName,
                                basename(dirname($entry['plugin_file'])) . '/Plugin.php'
                            )
                        );
                        $this->assertArrayNotHasKey(
                            $argName,
                            $seen,
                            sprintf(
                                'Parâmetro nomeado duplicado "$%s" em new %s(...) dentro de %s',
                                $argName,
                                $shortName,
                                basename(dirname($entry['plugin_file'])) . '/Plugin.php'
                            )
                        );
                        $seen[$argName] = true;
                    }
                }
            }
        }

        if ($checkedFactories === 0) {
            $this->markTestSkipped('Nenhum plugin Ring 3 presente (modo Core OS Isolado).');
        }

        $this->assertGreaterThan(0, $checkedFactories);
    }

    /**
     * Extrai os parâmetros nomeados de nível 0 de todas as chamadas `new [...\\]<ShortName>(...)`.
     *
     * @param array<int, array{0:int,1:string,2:int}|string> $tokens
     * @return list<list<string>>
     */
    private function extractNamedArgsForConstructorCalls(array $tokens, string $shortName): array
    {
        $results = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_NEW) {
                continue;
            }

            // Avança espaço/comentário e lê o nome da classe (qualificado ou curto)
            $j = $i + 1;
            while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $j++;
            }

            $classExpr = '';
            while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_STRING, T_NS_SEPARATOR, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                $classExpr .= $tokens[$j][1];
                $j++;
            }

            $parts = explode('\\', ltrim($classExpr, '\\'));
            $calledShort = end($parts);
            if ($calledShort !== $shortName) {
                continue;
            }

            while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $j++;
            }
            if ($j >= $count || $tokens[$j] !== '(') {
                continue;
            }

            $depth = 0;
            $namedArgs = [];
            $expectArgStart = true;

            for ($k = $j; $k < $count; $k++) {
                $tok = $tokens[$k];
                if ($tok === '(' || $tok === '[') {
                    $depth++;
                    if ($depth === 1) {
                        $expectArgStart = true;
                    }
                    continue;
                }
                if ($tok === ')' || $tok === ']') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                    continue;
                }
                if ($depth !== 1) {
                    continue;
                }
                if ($tok === ',') {
                    $expectArgStart = true;
                    continue;
                }
                if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                if ($expectArgStart && is_array($tok) && $tok[0] === T_STRING) {
                    // Verifica se o próximo token significativo é ':'
                    $next = $k + 1;
                    while ($next < $count && is_array($tokens[$next]) && in_array($tokens[$next][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        $next++;
                    }
                    if ($next < $count && $tokens[$next] === ':') {
                        $namedArgs[] = $tok[1];
                    }
                }
                $expectArgStart = false;
            }

            $results[] = $namedArgs;
        }

        return $results;
    }
}
