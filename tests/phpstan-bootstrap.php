<?php
/**
 * Loads the classes of the PrestaShop in the current folder for PHPStan. It needs no database.
 */
define('_PS_ADMIN_DIR_', getcwd() . '/admin');
define('_DB_PREFIX_', 'ps_');
define('_DB_NAME_', 'prestashop');
define('_MYSQL_ENGINE_', 'InnoDB');
require getcwd() . '/config/defines.inc.php';
require getcwd() . '/autoload.php';
