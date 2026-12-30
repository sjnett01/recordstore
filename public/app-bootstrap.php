<?php
declare(strict_types=1);

$externalPrivateRoot = dirname(__DIR__).'/private';
$internalPrivateRoot = __DIR__.'/private';
$privateBootstrap = $externalPrivateRoot.'/src/bootstrap.php';
if (!getenv('RECORDSTORE_CONFIG')
    && !is_readable($externalPrivateRoot.'/config.php')
    && is_readable($internalPrivateRoot.'/config.php')) {
    $privateBootstrap = $internalPrivateRoot.'/src/bootstrap.php';
}
if (!is_readable($privateBootstrap)) {
    $privateBootstrap = __DIR__.'/private/src/bootstrap.php';
}
if (!is_readable($privateBootstrap)) {
    http_response_code(500);
    exit('Private application files are unavailable.');
}
$privateRootPath=dirname(dirname($privateBootstrap));
require $privateBootstrap;
