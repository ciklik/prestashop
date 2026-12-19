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
 * Droit d'onglet exigé par l'action d'un écran d'administration du module.
 *
 * PrestaShop reprend aussi l'action du paramètre « action » de la requête,
 * sans regarder les droits de l'employé : seules les actions prévues par
 * l'écran passent, chacune avec son droit.
 */
class AdminActionGuard
{
    /**
     * @param mixed $action Action retenue par le contrôleur ($this->action)
     * @param array $rights Action prévue => droit exigé (view, add, edit) ; toute autre action est refusée
     * @param callable $access Vérification d'un droit par le contrôleur (AdminController::access)
     *
     * @return bool
     */
    public static function isAllowed($action, array $rights, callable $access)
    {
        if (null === $action || '' === $action) {
            return true;
        }

        if (!is_string($action) || !isset($rights[$action])) {
            return false;
        }

        return (bool) call_user_func($access, $rights[$action]);
    }
}
