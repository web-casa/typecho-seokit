<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

$finder = Finder::create()
    ->in([
        __DIR__ . '/Service',
        __DIR__ . '/tests',
    ])
    ->append([
        __DIR__ . '/Plugin.php',
        __DIR__ . '/PublicAction.php',
        __DIR__ . '/AdminAction.php',
    ]);

// IMPORTANT: header_comment is explicitly disabled so Plugin::parseInfo()
// continues to read the class-level PHPDoc as the first T_DOC_COMMENT token.
return (new Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PSR12' => true,
        'declare_strict_types' => true,
        'ordered_imports' => ['sort_algorithm' => 'alpha'],
        'no_unused_imports' => true,
        'header_comment' => false,
        'single_quote' => true,
        'trailing_comma_in_multiline' => false,
        'phpdoc_scalar' => true,
        'blank_line_before_statement' => [
            'statements' => ['return']
        ]
    ])
    ->setFinder($finder);
