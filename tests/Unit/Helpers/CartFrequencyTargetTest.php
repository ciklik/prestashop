<?php
/**
 * @author    Metrogeek SAS <support@ciklik.co>
 * @copyright Since 2017 Metrogeek SAS
 * @license   https://opensource.org/license/afl-3-0-php/ Academic Free License (AFL 3.0)
 */

declare(strict_types=1);

namespace PrestaShop\Module\Ciklik\Tests\Unit\Helpers;

use PHPUnit\Framework\TestCase;
use PrestaShop\Module\Ciklik\Helpers\CartFrequencyTarget;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Seul le produit choisi par le client reçoit la fréquence, jamais un cadeau
 * ajouté par une règle panier pendant la même requête
 */
class CartFrequencyTargetTest extends TestCase
{
    public function testTheChosenProductReceivesTheFrequency()
    {
        $this->assertTrue(CartFrequencyTarget::isChosenProduct(9, 9));
    }

    public function testAGiftAddedByACartRuleIsIgnored()
    {
        $this->assertFalse(CartFrequencyTarget::isChosenProduct(10, 9));
    }

    public function testWithoutPostedProductTheUpdateIsKept()
    {
        $this->assertTrue(CartFrequencyTarget::isChosenProduct(9, null));
    }
}
