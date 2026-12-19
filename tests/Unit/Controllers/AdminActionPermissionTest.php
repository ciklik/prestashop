<?php
/**
 * @author    Metrogeek SAS <support@ciklik.co>
 * @copyright Since 2017 Metrogeek SAS
 * @license   https://opensource.org/license/afl-3-0-php/ Academic Free License (AFL 3.0)
 */

declare(strict_types=1);

namespace PrestaShop\Module\Ciklik\Tests\Unit\Controllers;

use PHPUnit\Framework\TestCase;
use PrestaShop\Module\Ciklik\Helpers\AdminActionGuard;

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/../../../controllers/admin/AdminCiklikFrequenciesController.php';
require_once __DIR__ . '/../../../controllers/admin/AdminConfigureCiklikController.php';

/**
 * Écrans Fréquences et Configuration : une action n'écrit qu'avec le droit
 * de l'onglet, quelle que soit la façon dont elle est demandée
 */
class AdminActionPermissionTest extends TestCase
{
    const REFUSED = 'You do not have permission to edit this.';

    /**
     * Sans action, rien à contrôler ; action prévue : son droit ; autre action : refusée
     */
    public function testGuardChecksPlannedActionsAndRefusesOthers()
    {
        $rights = ['save' => 'edit'];
        $granted = function ($right) {
            return 'edit' === $right;
        };
        $denied = function () {
            return false;
        };

        $this->assertTrue(AdminActionGuard::isAllowed(null, $rights, $denied));
        $this->assertTrue(AdminActionGuard::isAllowed('', $rights, $denied));
        $this->assertTrue(AdminActionGuard::isAllowed('save', $rights, $granted));
        $this->assertFalse(AdminActionGuard::isAllowed('save', $rights, $denied));
        $this->assertFalse(AdminActionGuard::isAllowed('delete', $rights, $granted));
        $this->assertFalse(AdminActionGuard::isAllowed(['save'], $rights, $granted));
    }

    /**
     * Fréquences : add, update, delete ou save sans droit ne passent pas
     */
    public function testFrequenciesRefuseActionsWithoutRights()
    {
        foreach (['add', 'update', 'delete', 'status', 'bulkdisableSelection', 'export'] as $action) {
            $controller = $this->frequencies($action, ['view', 'add', 'edit', 'delete']);
            $this->assertNull($controller->action, $action);
            $this->assertSame([self::REFUSED], $controller->errors, $action);
        }

        $this->assertNull($this->frequencies('save', ['view'])->action);
        $this->assertNull($this->frequencies('save', ['view', 'add'], 4)->action);
        $this->assertNull($this->frequencies('new', ['view', 'edit'])->action);
    }

    /**
     * Fréquences : formulaire d'ajout et enregistrement passent avec le droit voulu
     */
    public function testFrequenciesKeepActionsOfAuthorizedEmployees()
    {
        $this->assertSame('new', $this->frequencies('new', ['add'])->action);
        $this->assertSame('save', $this->frequencies('save', ['add'])->action);
        $this->assertSame('save', $this->frequencies('save', ['edit'], 4)->action);

        $controller = $this->frequencies(null, []);
        $this->assertNull($controller->action);
        $this->assertSame([], $controller->errors);
    }

    /**
     * Fréquences : création et modification vérifient aussi leur droit
     */
    public function testFrequencyWritesCheckTheirOwnRight()
    {
        $controller = $this->frequencies(null, ['view', 'edit']);
        $this->assertFalse($controller->processAdd());
        $this->assertSame([self::REFUSED], $controller->errors);

        $controller = $this->frequencies(null, ['view', 'add']);
        $this->assertFalse($controller->processUpdate());
        $this->assertSame([self::REFUSED], $controller->errors);
    }

    /**
     * Fréquences : l'ajout par catégorie, traité hors du cœur, exige aussi le droit de modification
     */
    public function testCategoryAssignmentRequiresEditRight()
    {
        $method = new \ReflectionMethod(\AdminCiklikFrequenciesController::class, 'processCategoryAssignment');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $controller = $this->frequencies(null, ['view', 'add']);
        $method->invoke($controller, true);
        $this->assertSame([self::REFUSED], $controller->errors);
    }

    /**
     * Configuration : seul l'enregistrement des options passe, avec le droit de modification
     */
    public function testConfigurationOnlyAllowsOptionsWithEditRight()
    {
        foreach (['add', 'update', 'delete', 'save', 'bulkdelete', 'updateFields', 'export'] as $action) {
            $controller = $this->configuration($action, ['view', 'add', 'edit', 'delete']);
            $this->assertNull($controller->action, $action);
            $this->assertSame([self::REFUSED], $controller->errors, $action);
        }

        $this->assertNull($this->configuration('update_options', ['view'])->action);
        $this->assertSame('update_options', $this->configuration('update_options', ['edit'])->action);
    }

    /**
     * Configuration : l'enregistrement des options vérifie aussi le droit de modification
     */
    public function testConfigurationOptionsWriteChecksEditRight()
    {
        $method = new \ReflectionMethod(\AdminConfigureCiklikController::class, 'processUpdateOptions');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $controller = $this->configuration(null, ['view']);
        $method->invoke($controller);
        $this->assertSame(0, $controller->updateOptionsCalls);
        $this->assertSame([self::REFUSED], $controller->errors);

        $controller = $this->configuration(null, ['edit']);
        $method->invoke($controller);
        $this->assertSame(1, $controller->updateOptionsCalls);
        $this->assertSame([], $controller->errors);
    }

    private function frequencies($action, array $rights, $idObject = 0)
    {
        $controller = new \AdminCiklikFrequenciesController();
        $controller->coreAction = $action;
        $controller->grantedRights = $rights;
        $controller->id_object = $idObject;
        $controller->initProcess();

        return $controller;
    }

    private function configuration($action, array $rights)
    {
        $controller = new \AdminConfigureCiklikController();
        $controller->coreAction = $action;
        $controller->grantedRights = $rights;
        $controller->initProcess();

        return $controller;
    }
}
