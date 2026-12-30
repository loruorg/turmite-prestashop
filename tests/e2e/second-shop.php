<?php
/**
 * Runs in the shop container. Makes a second shop at /two/ with its own IPN secret.
 *
 * Run it two times: PrestaShop reads at the start of the process if multistore is on, and only then saves a setting for one shop.
 */
require '/var/www/html/config/config.inc.php';

Configuration::updateGlobalValue('PS_MULTISHOP_FEATURE_ACTIVE', 1);
$id = (int) Shop::getIdByName('Second');
if ($id === 0) {
    $shop = new Shop();
    $shop->active = true;
    $shop->id_shop_group = 1;
    $shop->name = 'Second';
    $shop->id_category = 2;
    $shop->theme_name = (new Shop(1))->theme_name;
    $shop->add();
    $shop->copyShopData(1);
    $id = (int) $shop->id;

    $url = new ShopUrl();
    $url->id_shop = $id;
    $url->domain = $url->domain_ssl = (string) Configuration::get('PS_SHOP_DOMAIN');
    $url->physical_uri = '/';
    $url->virtual_uri = 'two/';
    $url->main = true;
    $url->active = true;
    $url->add();
}
if (!Shop::isFeatureActive()) {
    exit;
}
Shop::setContext(Shop::CONTEXT_SHOP, $id);
Module::getInstanceByName('turmite')->enable();
Configuration::updateValue('TURMITE_IPN_SECRET', 'second-secret', false, null, $id);
Tools::generateHtaccess();
echo $id;
