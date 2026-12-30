<?php

return (new PhpCsFixer\Config())
    ->setUnsupportedPhpVersionAllowed(true)
    ->setRules([
        '@Symfony' => true,
        'blank_line_after_opening_tag' => false,
        'concat_space' => ['spacing' => 'one'],
        'global_namespace_import' => false,
        'native_function_invocation' => false,
        'no_superfluous_phpdoc_tags' => false,
        'phpdoc_summary' => false,
        'phpdoc_to_comment' => false,
        'phpdoc_align' => ['align' => 'left'],
        'single_line_throw' => false,
        'visibility_required' => ['elements' => ['method', 'property']],
        'yoda_style' => false,
    ])
    ->setFinder(PhpCsFixer\Finder::create()->in(__DIR__)->append([__FILE__]));
