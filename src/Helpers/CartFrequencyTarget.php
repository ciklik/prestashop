<?php
/**
 * @author    Metrogeek SAS <support@ciklik.co>
 * @copyright Since 2017 Metrogeek SAS
 * @license   https://opensource.org/license/afl-3-0-php/ Academic Free License (AFL 3.0)
 */

declare(strict_types=1);

namespace PrestaShop\Module\Ciklik\Helpers;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Dit si une mise à jour de quantité du panier concerne le produit choisi par
 * le client, seul produit qui peut recevoir la fréquence envoyée par la fiche.
 *
 * Une règle panier « produit offert » ajoute son cadeau pendant la même
 * requête que l'ajout au panier : le hook actionCartUpdateQuantityBefore est
 * alors appelé une seconde fois pour le cadeau, avec le même POST. Sans cette
 * garde, le cadeau recevait la fréquence et devenait un produit de
 * l'abonnement.
 */
class CartFrequencyTarget
{
    /**
     * Le drapeau auto_add_cart_rule du hook ne distingue pas le cadeau : il
     * vaut true par défaut pour tout ajout. Seul l'id_product du POST désigne
     * le produit choisi.
     *
     * @param int $productId produit mis à jour dans le panier
     * @param int|null $postedProductId id_product du POST, null s'il est absent
     *
     * @return bool
     */
    public static function isChosenProduct($productId, $postedProductId)
    {
        if ($postedProductId === null) {
            return true;
        }

        return (int) $postedProductId === (int) $productId;
    }
}
