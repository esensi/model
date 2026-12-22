<?php

namespace PhpCsFixer;

$cacheDir = getenv('TRAVIS') ? getenv('HOME').'/.php-cs-fixer' : __DIR__;

return (new Config())
    ->setUsingCache(true)
    ->setCacheFile($cacheDir.'/.php_cs.cache')
    ->setRules([
        '@PSR2' => true,
        '@Symfony' => true,
        'multiline_whitespace_before_semicolons' => ['strategy' => 'no_multi_line'],
        'not_operator_with_space' => true,
        'ordered_imports' => true,
        'phpdoc_order' => true,
        'psr_autoloading' => false,
        'array_syntax' => ['syntax' => 'short'],
        'binary_operator_spaces' => ['operators' => ['=>' => null, '=' => null]],
    ])
    ->setFinder(
        Finder::create()
            ->in(__DIR__.'/src')
            ->in(__DIR__.'/tests')
    );
