<?php
/**
 * @author    Ciklik SAS <support@ciklik.co>
 * @copyright Since 2017 Metrogeek SAS
 * @license   https://opensource.org/license/afl-3-0-php/ Academic Free License (AFL 3.0)
 */
$autoloadPath = __DIR__ . '/vendor/autoload.php';

if (file_exists($autoloadPath)) {
    require_once $autoloadPath;
}

use PrestaShop\Module\Ciklik\Addons\Account;
use PrestaShop\Module\Ciklik\Api\Shop;
use PrestaShop\Module\Ciklik\Api\Subscription;
use PrestaShop\Module\Ciklik\Data\CartSubscriptionData;
use PrestaShop\Module\Ciklik\Data\OrderData;
use PrestaShop\Module\Ciklik\Data\PaymentMethodData;
use PrestaShop\Module\Ciklik\Data\PendingPaymentData;
use PrestaShop\Module\Ciklik\Data\ShopData;
use PrestaShop\Module\Ciklik\Helpers\CartFrequencyTarget;
use PrestaShop\Module\Ciklik\Helpers\PriceHelper;
use PrestaShop\Module\Ciklik\Helpers\ProductPriceResolver;
use PrestaShop\Module\Ciklik\Helpers\SubscriptionHelper;
use PrestaShop\Module\Ciklik\Helpers\UpsellEligibility;
use PrestaShop\Module\Ciklik\Helpers\UuidHelper;
use PrestaShop\Module\Ciklik\Install\Installer;
use PrestaShop\Module\Ciklik\Managers\CiklikAttribute;
use PrestaShop\Module\Ciklik\Managers\CiklikCombination;
use PrestaShop\Module\Ciklik\Managers\CiklikCustomer;
use PrestaShop\Module\Ciklik\Managers\CiklikFrequency;
use PrestaShop\Module\Ciklik\Managers\CiklikItemFrequency;
use PrestaShop\Module\Ciklik\Managers\CiklikRefund;
use PrestaShop\Module\Ciklik\Managers\CiklikSpecificPrice;
use PrestaShop\Module\Ciklik\Managers\CiklikSubscribable;
use PrestaShop\Module\Ciklik\Managers\CiklikSubscriptionTransformer;
use PrestaShop\Module\Ciklik\Managers\CustomerEmailSync;
use PrestaShop\PrestaShop\Core\Checkout\TermsAndConditions;
use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Ciklik extends PaymentModule
{
    use Account;

    const VERSION = '1.30.0';
    const CONFIG_API_TOKEN = 'CIKLIK_API_TOKEN';
    const CONFIG_MODE = 'CIKLIK_MODE';
    const CONFIG_HOST = 'CIKLIK_HOST';
    const CONFIG_PURCHASE_TYPE_ATTRIBUTE_GROUP_ID = 'CIKLIK_PURCHASE_TYPE_ATTRIBUTE_GROUP_ID';
    const CONFIG_FREQUENCIES_ATTRIBUTE_GROUP_ID = 'CIKLIK_FREQUENCIES_ATTRIBUTE_GROUP_ID';
    const CONFIG_ONEOFF_ATTRIBUTE_ID = 'CIKLIK_ONEOFF_ATTRIBUTE_ID';
    const CONFIG_SUBSCRIPTION_ATTRIBUTE_ID = 'CIKLIK_SUBSCRIPTION_ATTRIBUTE_ID';
    const CONFIG_DEFAULT_SUBSCRIPTION_ATTRIBUTE_ID = 'CIKLIK_DEFAULT_SUBSCRIPTION_ATTRIBUTE_ID';
    const CONFIG_PRODUCT_NAME_SUFFIXES = 'CIKLIK_PRODUCT_NAME_SUFFIXES';
    const CONFIG_WEBSERVICE_ID = 'CIKLIK_WEBSERVICE_ID';
    const CONFIG_DELEGATE_OPTIONS_DISPLAY = 'CIKLIK_DELEGATE_OPTIONS_DISPLAY';
    const CONFIG_DEBUG_LOGS_ENABLED = 'CIKLIK_DEBUG_LOGS_ENABLED';
    const MODULE_ADMIN_CONTROLLER = 'AdminConfigureCiklik';
    const CONFIG_ORDER_STATE = 'CIKLIK_ORDER_STATE';
    const CONFIG_ENABLE_CREATION_ORDER_STATE = 'CIKLIK_ENABLE_CREATION_ORDER_STATE';
    const CONFIG_CREATION_ORDER_STATE = 'CIKLIK_CREATION_ORDER_STATE';
    // État « en attente de paiement » créé par le module (paiement PayPal par prélèvement bancaire non encaissé).
    const CONFIG_OS_AWAITING_PAYMENT = 'CIKLIK_OS_AWAITING_PAYMENT';
    const CONFIG_ENABLE_ENGAGEMENT = 'CIKLIK_ENABLE_ENGAGEMENT';
    const CONFIG_ENGAGEMENT_INTERVAL = 'CIKLIK_ENGAGEMENT_INTERVAL';
    const CONFIG_ENGAGEMENT_INTERVAL_COUNT = 'CIKLIK_ENGAGEMENT_INTERVAL_COUNT';
    const CONFIG_ALLOW_CHANGE_NEXT_BILLING = 'CIKLIK_ALLOW_CHANGE_NEXT_BILLING';
    const CONFIG_ENABLE_SKIP_NEXT_DELIVERY = 'CIKLIK_ENABLE_SKIP_NEXT_DELIVERY';
    const CONFIG_ENABLE_CUSTOMER_GROUP_ASSIGNMENT = 'CIKLIK_ENABLE_CUSTOMER_GROUP_ASSIGNMENT';
    const CONFIG_CUSTOMER_GROUP_TO_ASSIGN = 'CIKLIK_CUSTOMER_GROUP_TO_ASSIGN';
    const CONFIG_ENABLE_CHANGE_INTERVAL = 'CIKLIK_ENABLE_CHANGE_INTERVAL';
    const CONFIG_ENABLE_UPSELL = 'CIKLIK_ENABLE_UPSELL';
    const CONFIG_USE_FREQUENCY_MODE = 'CIKLIK_FREQUENCY_MODE';
    const CONFIG_FALLBACK_TO_DEFAULT_ATTRIBUTE = 'CIKLIK_FALLBACK_TO_DEFAULT_ATTRIBUTE';
    const CONFIG_ENABLE_ORDER_THREAD = 'CIKLIK_ENABLE_ORDER_THREAD';
    const CONFIG_ORDER_THREAD_STATUS = 'CIKLIK_ORDER_THREAD_STATUS';
    const CONFIG_FREQUENCY_PRICE_BASE = 'CIKLIK_FREQUENCY_PRICE_BASE';
    // Récap panier (hook displayShoppingCartFooter) — mode fréquence uniquement
    const CONFIG_CART_FOOTER_ENABLED = 'CIKLIK_CART_FOOTER_ENABLED';
    const CONFIG_CART_FOOTER_MESSAGE = 'CIKLIK_CART_FOOTER_MESSAGE';
    const CONFIG_CART_ALERT_MIXED_ENABLED = 'CIKLIK_CART_ALERT_MIXED_ENABLED';
    const CONFIG_CART_ALERT_MIXED_MESSAGE = 'CIKLIK_CART_ALERT_MIXED_MESSAGE';
    const CONFIG_CART_ALERT_FREQ_ENABLED = 'CIKLIK_CART_ALERT_FREQ_ENABLED';
    const CONFIG_CART_ALERT_FREQ_MESSAGE = 'CIKLIK_CART_ALERT_FREQ_MESSAGE';
    const CONFIG_ENABLE_SUBSCRIPTION_CONSENT = 'CIKLIK_ENABLE_SUBSCRIPTION_CONSENT';
    const CONFIG_CHRONOPOST_SEARCH_ENABLED = 'CIKLIK_CHRONOPOST_SEARCH_ENABLED';
    /**
     * @var Monolog\Logger
     */
    private $logger;
    private $container;
    private $hooks;
    /**
     * Cache par requête HTTP des infos « subscribable » + « fréquence panier »
     * utilisées par hookDisplayCartExtraProductInfo. Une seule requête BDD par
     * panier, indépendamment du nombre de lignes affichées.
     *
     * @var array<int, array{subscribable: array<int, true>, frequencies: array<int, array>}>
     */
    private $cartExtraInfoCache = [];
    /**
     * Paiements en attente du client connecté, lus au plus une fois par
     * requête HTTP (voir getPendingPayments)
     *
     * @var PendingPaymentData[]|null
     */
    private $pendingPayments;

    /** @var CustomerEmailSync|null Adresses mémorisées entre les deux hooks d'enregistrement d'un client */
    private static $customerEmailSync;

    public function __construct()
    {
        $this->name = 'ciklik';
        $this->tab = 'payments_gateways';
        // Doit rester un littéral : le validateur PrestaShop Addons lit ce champ
        // par regex et refuse toute expression non-littérale (self::VERSION, etc.).
        // À garder synchronisé avec la constante VERSION ci-dessus.
        $this->version = '1.30.0';
        $this->author = 'Ciklik';
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->ps_versions_compliancy = [
            'min' => '1.7.0.0',
            'max' => '9.2.99',
        ];
        $this->controllers = [
            'account',
            'cancel',
            'external',
            'pendingpayment',
            'validation',
        ];
        $this->module_key = 'ad787a7f180e5ed32bf2effd4ca36520';

        parent::__construct();

        $this->displayName = $this->l('Ciklik');
        $this->description = $this->l('Description');
        if ($this->container === null) {
            $this->container = new PrestaShop\ModuleLibServiceContainer\DependencyInjection\ServiceContainer(
                $this->name,
                $this->getLocalPath()
            );
        }
    }

    /**
     * @return bool
     */
    public function install()
    {
        if (!parent::install()) {
            return false;
        }

        if (self::isCiklikAddonsBuild()) {
            $this->getService('prestashop.module.ciklik.ps_accounts_installer')->install();
        }

        return (new Installer())->install($this);
    }

    /**
     * @return bool
     */
    public function uninstall()
    {
        $installer = new Installer();

        return $installer->uninstall() && parent::uninstall();
    }

    /**
     * Page de configuration du module
     */
    public function getContent()
    {
        if (self::isCiklikAddonsBuild()) {
            // Chargement du gestionnaire de dépendances
            $mboInstaller = new Prestashop\ModuleLibMboInstaller\DependencyBuilder($this);

            if (!$mboInstaller->areDependenciesMet()) {
                $dependencies = $mboInstaller->handleDependencies();

                $this->smarty->assign('dependencies', $dependencies);

                return $this->display(__FILE__, 'views/templates/admin/dependency_builder.tpl');
            }
        }
        Tools::redirectAdmin($this->context->link->getAdminLink(static::MODULE_ADMIN_CONTROLLER));
    }

    /**
     * Hook appelé après la création d'un attribut
     *
     * Uniquement pour PS 8.0+
     *
     * @param array $params
     */
    public function hookActionAttributeSave(array $params)
    {
        if (CiklikAttribute::isFrequencyAttribute((int) $params['id_attribute'])) {
            CiklikFrequency::save(
                (int) $params['id_attribute'],
                Tools::getValue('interval'),
                (int) Tools::getValue('interval_count'),
                (int) Tools::getValue('id_frequency', 0)
            );
        }
    }

    /**
     * Hook appelé après la suppression d'un attribut
     *
     * @param array $params
     */
    public function hookActionAttributeDelete(array $params)
    {
        CiklikFrequency::deleteByIdAttribute((int) $params['id_attribute']);
    }

    /**
     * Hook appelé après la création d'une nouvelle boutique
     *
     * @param array $params
     */
    public function hookActionObjectShopAddAfter(array $params)
    {
        if (empty($params['object'])) {
            return;
        }

        /** @var Shop $shop */
        $shop = $params['object'];

        if (false === Validate::isLoadedObject($shop)) {
            return;
        }

        $this->addCheckboxCarrierRestrictionsForModule([(int) $shop->id]);
        $this->addCheckboxCountryRestrictionsForModule([(int) $shop->id]);

        if ($this->currencies_mode === 'checkbox') {
            $this->addCheckboxCurrencyRestrictionsForModule([(int) $shop->id]);
        } elseif ($this->currencies_mode === 'radio') {
            $this->addRadioCurrencyRestrictionsForModule([(int) $shop->id]);
        }
    }

    /**
     * @param array $params
     */
    public function hookDisplayAttributeForm(array $params)
    {
        if (CiklikAttribute::isFrequencyAttribute((int) $params['id_attribute'])) {
            $translator = $this->getTranslator();

            $this->context->smarty->assign([
                'frequency' => CiklikFrequency::getByIdAttribute((int) $params['id_attribute']),
                'intervals' => [
                    [
                        'label' => $translator->trans('Mensuel', [], 'Modules.Ciklik'),
                        'value' => 'month',
                    ],
                    [
                        'label' => $translator->trans('Hebdomadaire', [], 'Modules.Ciklik'),
                        'value' => 'week',
                    ],
                    [
                        'label' => $translator->trans('Journalier', [], 'Modules.Ciklik'),
                        'value' => 'day',
                    ],
                ],

                'interval_counts' => range(1, 32),
            ]);

            return $this->context->smarty->fetch('module:ciklik/views/templates/hook/displayAttributeForm.tpl');
        }
    }

    /*
     * Hook pour PS 8.0+
     */
    public function hookActionAfterUpdateProductFormHandler(array $params)
    {
        $idProduct = (int) $params['form_data']['id'];

        if (!Configuration::get(self::CONFIG_USE_FREQUENCY_MODE)) {
            $this->syncSubscribable($idProduct);

            return;
        }

        $this->saveProductFrequencies($idProduct);
    }

    /**
     * Envoi du produit à Ciklik après son enregistrement, sans jamais faire échouer l'enregistrement : Ciklik
     * injoignable (Guzzle 7 lève ConnectException), l'envoi est marqué en échec par handle() et la fiche propose
     * « Renvoyer à Ciklik »
     *
     * @param int $idProduct
     */
    private function syncSubscribable($idProduct)
    {
        try {
            CiklikSubscribable::handle((int) $idProduct);
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('Ciklik - envoi du produit ' . (int) $idProduct . ' à Ciklik échoué : exception ' . get_class($e), 3);
        }
    }

    /**
     * Sauvegarde les associations produit/fréquences depuis le formulaire produit BO
     *
     * @param int $idProduct ID du produit
     */
    private function saveProductFrequencies($idProduct)
    {
        // Ne rien faire si la requête ne contient pas les données Ciklik
        // (mise à jour via module externe, API, connecteur Sage, etc.)
        if (!Tools::getIsset('ciklik_subscription_enabled')) {
            return;
        }

        $enabled = (bool) Tools::getValue('ciklik_subscription_enabled');

        // Supprime les anciennes associations
        Db::getInstance()->delete('ciklik_product_frequency', 'id_product = ' . (int) $idProduct);

        // Ajoute les nouvelles associations si activé
        if ($enabled) {
            $frequencies = Tools::getValue('ciklik_frequencies', []);
            if (!empty($frequencies)) {
                foreach ($frequencies as $frequencyId) {
                    Db::getInstance()->insert('ciklik_product_frequency', [
                        'id_product' => (int) $idProduct,
                        'id_frequency' => (int) $frequencyId,
                    ]);
                }
            }
        }
    }

    /*
     * Hook pour PS 1.7.7+
     */
    public function hookActionObjectProductUpdateAfter(array $params)
    {
        if (!Configuration::get(self::CONFIG_USE_FREQUENCY_MODE)) {
            $this->syncSubscribable((int) $params['object']->id);
        }
    }

    public function hookActionObjectProductAddAfter(array $params)
    {
        if (!Configuration::get(self::CONFIG_USE_FREQUENCY_MODE)) {
            $this->syncSubscribable((int) $params['object']->id);
        }
    }

    public function hookActionProductDelete(array $params)
    {
        if (!Configuration::get(self::CONFIG_USE_FREQUENCY_MODE)) {
            if (isset($params['id_product'])) {
                CiklikSubscribable::deleteByIdProduct((int) $params['id_product']);
            } else {
                $this->syncSubscribable((int) $params['object']->id);
            }
        }
    }

    public function hookActionPresentPaymentOptions(array &$params)
    {
        /** @var Cart $cart */
        $cart = $params['cart'];

        if (CiklikSubscribable::cartHasSubscribable($cart)) {
            foreach ($params['paymentOptions'] as $module => $paymentOption) {
                if ($this->name !== $module) {
                    unset($params['paymentOptions'][$module]);
                }
            }
        }
    }

    /**
     * Ajoute une case à cocher de consentement à l'abonnement à l'étape paiement
     * lorsque le panier contient au moins un produit en abonnement.
     *
     * Le JS du thème (checkout.js) maintient le bouton « Commander » désactivé tant
     * que toutes les cases de #conditions-to-approve ne sont pas cochées : le
     * consentement est donc bloquant sans code additionnel côté thème.
     *
     * @param array $params
     *
     * @return TermsAndConditions|null
     */
    public function hookTermsAndConditions(array $params)
    {
        if (!Configuration::get(self::CONFIG_ENABLE_SUBSCRIPTION_CONSENT)) {
            return null;
        }

        $cart = $this->context->cart;

        if (!Validate::isLoadedObject($cart) || !CiklikSubscribable::cartHasSubscribable($cart)) {
            return null;
        }

        $termsAndConditions = new TermsAndConditions();
        $termsAndConditions
            ->setText($this->l('I confirm that this order contains a subscription that will be renewed automatically'))
            // Ne jamais réutiliser l'identifiant « terms-and-conditions » :
            // ConditionsToApproveFinder déduplique par identifiant et la case CGV native serait remplacée.
            ->setIdentifier('ciklik-subscription-consent');

        return $termsAndConditions;
    }

    /**
     * @param array $params
     *
     * @return array Doit toujours retourner un tableau
     */
    public function hookPaymentOptions(array $params)
    {
        /** @var Cart $cart */
        $cart = $params['cart'];

        if (false === Validate::isLoadedObject($cart) || false === $this->checkCurrency($cart)) {
            return [];
        }

        $paymentOptions = [];

        if (CiklikSubscribable::cartHasSubscribable($cart)) {
            try {
                $shopData = (new Shop($this->context->link))->whoIAm();
            } catch (Throwable $e) {
                // Ciklik injoignable (Guzzle 7 lève ConnectException) : pas de moyen de paiement Ciklik, pas d'erreur
                // fatale, cause journalisée
                PrestaShopLogger::addLog('Ciklik payment options - Ciklik unreachable - exception ' . get_class($e), 2, null, 'Ciklik', null, true);
                $shopData = null;
            }

            if ($shopData instanceof ShopData && count($shopData->paymentMethods)) {
                $language = new Language($this->context->cart->id_lang);

                // Avertissement de paiement en attente, avec le moyen de paiement choisi
                $pendingPaymentWarning = $this->renderPendingPaymentWarning();

                foreach ($shopData->paymentMethods as $method) {
                    // PayPal refuse un paiement de 0 € : la carte enregistre le moyen sans rien encaisser.
                    if ($method->class_key === 'PaypalVault' && (float) $cart->getOrderTotal(true, Cart::BOTH) <= 0.009) {
                        continue;
                    }
                    $paymentOptions[] = $this->mountPaymentOption($method, $language, $pendingPaymentWarning);
                }
            }
        }

        return $paymentOptions;
    }

    private function mountPaymentOption(PaymentMethodData $method, Language $language, $additionalHtml = '')
    {
        $paymentOption = new PaymentOption();
        $paymentOption->setModuleName($this->name);
        $paymentOption->setCallToActionText(
            array_key_exists($language->iso_code, $method->name)
                ? $method->name[$language->iso_code]
                : $method->name[current(array_keys($method->name))]
        );
        $paymentOption->setAction($this->context->link->getModuleLink($this->name, 'external', [], true));

        $paymentOption->setInputs([
            'token' => [
                'name' => 'class_key',
                'type' => 'hidden',
                'value' => $method->class_key,
            ],
        ]);

        $paymentOption->setAdditionalInformation(
            $additionalHtml . $this->context->smarty->fetch("module:ciklik/views/templates/front/paymentOption{$method->class_key}.tpl")
        );
        $paymentOption->setLogo(Media::getMediaPath(_PS_MODULE_DIR_ . $this->name . "/views/img/option/{$method->class_key}.png"));

        return $paymentOption;
    }

    /**
     * Affiche les informations d'abonnement et de remboursement sur la page commande BO migrée.
     *
     * @since PrestaShop 1.7.7 Remplace displayAdminOrderLeft sur la page commande migrée
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayAdminOrderMainBottom(array $params)
    {
        return $this->renderAdminOrderBlocks($params);
    }

    /**
     * Repli pour les versions < 1.7.7 (page commande BO non migrée).
     * Le hook legacy displayAdminOrder fournit le même $params['id_order'].
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayAdminOrder(array $params)
    {
        return $this->renderAdminOrderBlocks($params);
    }

    /**
     * Rendu des blocs abonnement + remboursement de la page commande BO.
     * Partagé entre la page migrée (1.7.7+) et la page legacy (< 1.7.7).
     *
     * @param array $params
     *
     * @return string
     */
    private function renderAdminOrderBlocks(array $params)
    {
        if (empty($params['id_order'])) {
            return '';
        }

        $order = new Order((int) $params['id_order']);

        if (false === Validate::isLoadedObject($order)) {
            return '';
        }

        require_once dirname(__FILE__) . '/controllers/hook/DisplayRefundsHookController.php';
        require_once dirname(__FILE__) . '/controllers/hook/DisplayOrderSubscriptionInfoHookController.php';

        $refundsController = new DisplayRefundsHookController($this);
        $subscriptionController = new DisplayOrderSubscriptionInfoHookController($this);

        $output = '';

        // Afficher les informations d'abonnement
        $output .= $subscriptionController->run($params);

        // Afficher les informations de remboursement si nécessaire
        if ($order->module === $this->name && CiklikRefund::canRun()) {
            $output .= $refundsController->run($params);
        }

        return $output;
    }

    /**
     * Affiche le lien "Mes abonnements" dans le compte client
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayCustomerAccount(array $params)
    {
        $this->assignThemeVariables();
        $this->context->smarty->assign([
            'transactionsLink' => $this->context->link->getModuleLink(
                $this->name,
                'account'
            ),
        ]);

        return $this->context->smarty->fetch('module:ciklik/views/templates/hook/displayCustomerAccount.tpl');
    }

    /**
     * Affiche les informations de transaction sur la page de confirmation de commande
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayOrderConfirmation(array $params)
    {
        if (empty($params['order'])) {
            return '';
        }

        /** @var Order $order */
        $order = $params['order'];

        if (false === Validate::isLoadedObject($order) || $order->module !== $this->name) {
            return '';
        }

        $transaction = '';

        if ($order->getOrderPaymentCollection()->count()) {
            /** @var OrderPayment $orderPayment */
            $orderPayment = $order->getOrderPaymentCollection()->getFirst();
            $transaction = $orderPayment->transaction_id;
        }

        $this->context->smarty->assign([
            'moduleName' => $this->name,
            'transaction' => $transaction,
        ]);

        return $this->context->smarty->fetch('module:ciklik/views/templates/hook/displayOrderConfirmation.tpl');
    }

    /**
     * Affiche les informations de transaction sur le détail de commande (suivi invité et compte client)
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayOrderDetail(array $params)
    {
        if (empty($params['order'])) {
            return '';
        }

        /** @var Order $order */
        $order = $params['order'];

        if (false === Validate::isLoadedObject($order) || $order->module !== $this->name) {
            return '';
        }

        $transaction = '';

        if ($order->getOrderPaymentCollection()->count()) {
            /** @var OrderPayment $orderPayment */
            $orderPayment = $order->getOrderPaymentCollection()->getFirst();
            $transaction = $orderPayment->transaction_id;
        }

        $this->context->smarty->assign([
            'moduleName' => $this->name,
            'transaction' => $transaction,
            'payment_pending' => $this->isPaymentPending($order),
        ]);

        return $this->context->smarty->fetch('module:ciklik/views/templates/hook/displayOrderDetail.tpl');
    }

    /**
     * Affiche les informations d'abonnement sur la page de retour paiement
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayPaymentReturn(array $params)
    {
        if (empty($params['order'])) {
            return '';
        }

        /** @var Order $order */
        $order = $params['order'];

        if (false === Validate::isLoadedObject($order) || $order->module !== $this->name) {
            return '';
        }

        $transaction = '';

        if ($order->getOrderPaymentCollection()->count()) {
            /** @var OrderPayment $orderPayment */
            $orderPayment = $order->getOrderPaymentCollection()->getFirst();
            $transaction = $orderPayment->transaction_id;
        }

        $subscriptionData = [];
        if (Configuration::get(self::CONFIG_USE_FREQUENCY_MODE)) {
            $cartSubscription = CartSubscriptionData::fromOrder($order);
            if ($cartSubscription->hasSubscribableItems()) {
                $subscriptionData = $cartSubscription->getItems();
            }
        }

        $this->context->smarty->assign([
            'moduleName' => $this->name,
            'transaction' => $transaction,
            'transactionsLink' => $this->context->link->getModuleLink(
                $this->name,
                'account'
            ),
            'subscription_items' => $subscriptionData,
            'payment_pending' => $this->isPaymentPending($order),
        ]);

        return $this->context->smarty->fetch('module:ciklik/views/templates/hook/displayPaymentReturn.tpl');
    }

    /**
     * La commande attend la confirmation du paiement par Ciklik (état « en attente de paiement » du module).
     *
     * @param Order $order
     *
     * @return bool
     */
    private function isPaymentPending(Order $order)
    {
        $awaiting = OrderData::awaitingPaymentState();

        return $awaiting > 0 && (int) $order->current_state === $awaiting;
    }

    /**
     * Affiche les informations d'abonnement sur la facture PDF
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayPDFInvoice(array $params)
    {
        if (empty($params['object'])) {
            return '';
        }

        /** @var OrderInvoice $orderInvoice */
        $orderInvoice = $params['object'];

        if (false === Validate::isLoadedObject($orderInvoice)) {
            return '';
        }

        $order = $orderInvoice->getOrder();

        if (false === Validate::isLoadedObject($order) || $order->module !== $this->name) {
            return '';
        }

        $transaction = '';

        if ($order->getOrderPaymentCollection()->count()) {
            /** @var OrderPayment $orderPayment */
            $orderPayment = $order->getOrderPaymentCollection()->getFirst();
            $transaction = $orderPayment->transaction_id;
        }

        $this->context->smarty->assign([
            'moduleName' => $this->name,
            'transaction' => $transaction,
        ]);

        return $this->context->smarty->fetch('module:ciklik/views/templates/hook/displayPDFInvoice.tpl');
    }

    public function hookModuleRoutes()
    {
        return [
            'module-ciklik-action' => [
                'rule' => 'ciklik/gateway/{request}',
                'keywords' => [
                    'request' => [
                        'regexp' => '.*',
                        'param' => 'request',
                    ],
                ],
                'controller' => 'gateway',
                'params' => [
                    'fc' => 'module',
                    'module' => $this->name,
                ],
            ],

            'module-ciklik-subscription' => [
                'rule' => 'ciklik/subscription/{uuid}/{action}',
                'keywords' => [
                    'uuid' => [
                        'regexp' => '.*',
                        'param' => 'uuid',
                    ],
                    'action' => [
                        'regexp' => '.*',
                        'param' => 'action',
                    ],
                ],
                'controller' => 'subscription',
                'params' => [
                    'fc' => 'module',
                    'module' => $this->name,
                ],
            ],

            'module-ciklik-rebill' => [
                'rule' => 'ciklik/rebill/{ciklik_order_id}',
                'keywords' => [
                    'ciklik_order_id' => [
                        'regexp' => '[0-9]*',
                        'param' => 'ciklik_order_id',
                    ],
                ],
                'controller' => 'rebill',
                'params' => [
                    'fc' => 'module',
                    'module' => $this->name,
                ],
            ],

            'module-ciklik-refund' => [
                'rule' => 'ciklik/refund',
                'controller' => 'refund',
                'params' => [
                    'fc' => 'module',
                    'module' => $this->name,
                ],
            ],
        ];
    }

    public function hookActionGetProductPropertiesBefore(array $params)
    {
        if (!Configuration::get(self::CONFIG_USE_FREQUENCY_MODE) && array_key_exists('quantity_wanted', $params['product'])) {
            $ciklik_attributes = static::getCiklikProductAttributes($params['product'], $this->context);

            if (count($ciklik_attributes) && isset($ciklik_attributes['current_id_product_attribute'])) {
                $params['product']['id_product_attribute'] = $ciklik_attributes['current_id_product_attribute'];
                $params['product']['ciklik'] = $ciklik_attributes;
            }
        }

        // Vérifie si la fonctionnalité d'upsell est activée dans la configuration
        // et si l'utilisateur est connecté (pas un employé)
        if (UpsellEligibility::isEnabled()
            && $this->context->controller instanceof ProductController // On ignore si nous sommes sur une page de catégorie
            && $this->context->customer !== null
            && $this->context->customer->isLogged()
            // On vérifie que le produit est le même que celui qui est affiché,
            // pour éviter les requêtes sur les produits de la même catégorie
            && $this->isCurrentProduct($params['product'])) {
            // Récupère les informations du client Ciklik à partir de l'ID client PrestaShop
            $ciklik_customer = CiklikCustomer::getByIdCustomer((int) $this->context->customer->id);
            $subscriptions = [];

            // Si le client a un UUID Ciklik valide
            if (array_key_exists('ciklik_uuid', $ciklik_customer)
                && !is_null($ciklik_customer['ciklik_uuid'])) {
                // Récupère tous les abonnements actifs du client ; Ciklik
                // injoignable (Guzzle 7 lève ConnectException) : pas d'upsell,
                // sans journal (une ligne par fiche produit vue)
                try {
                    $subscriptionsData = (new Subscription($this->context->link))
                        ->getAll(['query' => ['filter' => ['customer_id' => $ciklik_customer['ciklik_uuid']]]]);
                } catch (Throwable $e) {
                    $subscriptionsData = null;
                }

                // Si des abonnements sont trouvés, on les stocke
                if (!empty($subscriptionsData)) {
                    $subscriptions = $subscriptionsData;
                }
            }

            // Ajoute les informations d'upsell aux paramètres du produit :
            // - la liste des abonnements disponibles
            // - active la fonctionnalité d'upsell
            // - l'URL de base pour les actions sur l'abonnement
            $params['product']['available_subscriptions'] = $subscriptions;
            $params['product']['upsell'] = count($subscriptions) > 0 ? true : false;
            $params['product']['subcription_base_link'] = Tools::getShopDomainSsl(true) . '/ciklik/subscription';
        }
    }

    public function hookDisplayProductActions(array $params)
    {
        $this->assignThemeVariables();
        return $this->renderProductSubscriptionOptions($params);
    }

    /**
     * Repli pour les versions < 1.7.6 (hook displayProductActions absent).
     *
     * displayProductPriceBlock est appelé plusieurs fois par page, et aussi sur les
     * vignettes de listing et de produits associés. On ne rend qu'une seule fois, sur
     * le prix principal de la fiche produit : le type "after_price" n'est émis que par
     * product-prices.tpl (jamais par les miniatures), et on confirme le contexte fiche.
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayProductPriceBlock(array $params)
    {
        if (!isset($params['type']) || 'after_price' !== $params['type']) {
            return '';
        }

        if (!($this->context->controller instanceof ProductController)) {
            return '';
        }

        return $this->renderProductSubscriptionOptions($params);
    }

    /**
     * Rendu des options d'abonnement / upsell sur la fiche produit.
     *
     * Logique partagée entre displayProductActions (>= 1.7.6) et le repli
     * displayProductPriceBlock (< 1.7.6).
     *
     * @param array $params
     *
     * @return string
     */
    private function renderProductSubscriptionOptions(array $params)
    {
        // Un module tiers (ex. stripe_official) peut ré-exécuter ce hook en passant
        // l'objet Product brut au lieu du ProductLazyArray présenté par le cœur.
        // On ne rend que pour l'appel du thème : évite le fatal (accès tableau sur
        // objet) et un double affichage du sélecteur.
        if (!isset($params['product'])
            || (!is_array($params['product']) && !($params['product'] instanceof ArrayAccess))) {
            return '';
        }

        $idProduct = (int) $params['product']['id_product'];

        // Vérifier si au moins une des fonctionnalités est activée. Upsell :
        // même règle que le contrôleur qui reçoit l'ajout (UpsellEligibility),
        // produit chargé seulement quand l'upsell est proposé à ce client
        $hasUpsell = !empty($params['product']['upsell']) && $params['product']['upsell'] === true
            && null === UpsellEligibility::refusal(
                new Product($idProduct, false, (int) $this->context->language->id),
                (int) $this->context->customer->id
            );
        $hasSubscriptionMode = Configuration::get(self::CONFIG_USE_FREQUENCY_MODE);

        // Si aucune fonctionnalité n'est activée, ne rien afficher
        if (!$hasUpsell && !$hasSubscriptionMode) {
            return '';
        }

        // L'option CONFIG_FREQUENCY_PRICE_BASE contrôle UNIQUEMENT la base de calcul de la
        // réduction d'abonnement (sur quel prix le -% / -montant est appliqué). Le prix
        // « Achat unique » affiché reste toujours celui du panier (avec les règles de prix PS).
        $priceMode = ProductPriceResolver::normalizeMode(
            Configuration::get(self::CONFIG_FREQUENCY_PRICE_BASE)
        );

        // Prix « Achat unique » affiché : toujours le prix panier (net, avec règles de prix PS).
        // Attention : $params['product']['price'] est une string formatée en PS 1.7+
        // (ex : "142,44 €"), donc on privilégie price_amount si disponible.
        if (isset($params['product']['price_amount'])) {
            $displayPrice = (float) $params['product']['price_amount'];
        } else {
            $displayPrice = (float) Product::getPriceStatic($idProduct, true, null, 6);
        }

        // Base de calcul de la réduction d'abonnement :
        //  - gross : prix catalogue brut (sans appliquer les règles de prix PS) → la
        //    réduction abonnement n'est pas cumulée avec une éventuelle promo en cours.
        //  - net   : prix après règles de prix PS (identique au prix d'affichage), ce qui
        //    cumule la réduction abonnement avec les promos existantes.
        if ($priceMode === ProductPriceResolver::MODE_GROSS) {
            $subscriptionBasePrice = (float) Product::getPriceStatic($idProduct, true, null, 6, null, false, false);
        } else {
            $subscriptionBasePrice = $displayPrice;
        }

        // Pré-calculer la base de réduction abonnement pour toutes les combinaisons du
        // produit, selon le mode actif. Utilisée côté JS lors du changement de déclinaison
        // pour recalculer le prix d'abonnement sans dépendre du prix principal du DOM (qui
        // inclut toujours les règles de prix PS et casse donc le mode « gross »).
        $combinationRows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS(
            'SELECT id_product_attribute FROM ' . _DB_PREFIX_ . 'product_attribute WHERE id_product = ' . (int) $idProduct
        );
        $combinationIds = is_array($combinationRows)
            ? array_column($combinationRows, 'id_product_attribute')
            : [];

        $combinationPrices = ProductPriceResolver::buildCombinationPricesMap(
            $subscriptionBasePrice,
            $combinationIds,
            function ($idPa) use ($idProduct, $priceMode) {
                if ($priceMode === ProductPriceResolver::MODE_GROSS) {
                    return (float) Product::getPriceStatic($idProduct, true, (int) $idPa, 6, null, false, false);
                }

                return (float) Product::getPriceStatic($idProduct, true, (int) $idPa, 6);
            }
        );

        // Préparer les variables pour le template
        $templateVars = [
            'product' => $params['product'],
            'has_upsell' => $hasUpsell,
            'has_subscription_mode' => $hasSubscriptionMode,
            'ciklik_subscription_enabled' => false,
            'ciklik_frequencies' => [],
            // « Achat unique » : toujours le prix panier.
            'ciklik_product_price' => $displayPrice,
            'ciklik_product_price_formatted' => PriceHelper::formatPrice($displayPrice),
            // Base de calcul de la réduction abonnement (gross ou net selon la conf) ;
            // sert également de prix « barré » à côté du prix d'abonnement.
            'ciklik_subscription_base_price' => $subscriptionBasePrice,
            'ciklik_price_mode' => $priceMode,
            'ciklik_combination_prices_json' => ProductPriceResolver::encodeCombinationPricesJson($combinationPrices),
            // Jeton des actions d'abonnement (celui de Mes abonnements),
            // exigé par l'ajout en upsell
            'ciklik_token' => $hasUpsell ? Tools::getToken(false) : '',
        ];

        // Si le mode fréquence est activé, récupérer les données d'abonnement
        if ($hasSubscriptionMode) {
            $frequencies = CiklikFrequency::getFrequenciesForProduct($idProduct);

            // Pré-formater les prix pour chaque fréquence (compatibilité PS9).
            // Toutes les fréquences se calculent sur $subscriptionBasePrice.
            foreach ($frequencies as &$frequency) {
                $discountPercent = (float) ($frequency['discount_percent'] ?? 0);
                $discountPrice = (float) ($frequency['discount_price'] ?? 0);

                if ($discountPercent > 0) {
                    $discountedPrice = $subscriptionBasePrice * (1 - ($discountPercent / 100));
                } elseif ($discountPrice > 0) {
                    $discountedPrice = max(0, $subscriptionBasePrice - $discountPrice);
                } else {
                    $discountedPrice = $subscriptionBasePrice;
                }

                $frequency['formatted_discount_price'] = PriceHelper::formatPrice($discountPrice);
                $frequency['formatted_discounted_price'] = PriceHelper::formatPrice($discountedPrice);
                $frequency['formatted_original_price'] = PriceHelper::formatPrice($subscriptionBasePrice);
            }
            unset($frequency);

            $templateVars['ciklik_subscription_enabled'] = SubscriptionHelper::isSubscriptionEnabled($idProduct);
            $templateVars['ciklik_frequencies'] = $frequencies;
        }

        // Assigner toutes les variables au template
        $this->context->smarty->assign($templateVars);

        // Afficher le template principal qui gère les deux cas
        return $this->context->smarty->fetch('module:ciklik/views/templates/hook/displayProductActions.tpl');
    }

    public static function getCiklikProductAttributes($product, Context $context)
    {
        $query = new DbQuery();
        $query->select('pac.id_attribute, a.id_attribute_group');
        $query->from('product_attribute_combination', 'pac');
        $query->leftJoin('attribute', 'a', 'a.id_attribute = pac.id_attribute');
        $query->where('pac.id_product_attribute = ' . (int) $product['id_product_attribute']);
        $attributes = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($query);

        $ciklik_attributes = [
            'id_product' => $product['id_product'],
        ];

        $purchase_type_attribute = null;
        $frequency_attribute = null;
        $constraint_attributes_ids = [];

        if (count($attributes)) {
            foreach ($attributes as $attribute) {
                switch ($attribute['id_attribute_group']) {
                    case (int) Configuration::get(self::CONFIG_PURCHASE_TYPE_ATTRIBUTE_GROUP_ID):
                        $purchase_type_attribute = $attribute;
                        break;
                    case (int) Configuration::get(self::CONFIG_FREQUENCIES_ATTRIBUTE_GROUP_ID):
                        $frequency_attribute = $attribute;
                        break;
                    default:
                        $constraint_attributes_ids[] = (int) $attribute['id_attribute'];
                }
            }

            if (null !== $purchase_type_attribute) {
                if ((int) $purchase_type_attribute['id_attribute'] === (int) Configuration::get(self::CONFIG_ONEOFF_ATTRIBUTE_ID)) {
                    $ciklik_attributes['enabled'] = true;
                    $ciklik_attributes['selected'] = false;
                    $ciklik_attributes['reference_id_product_attribute'] = (int) $product['id_product_attribute'];
                    $ciklik_attributes['current_id_product_attribute'] = $ciklik_attributes['reference_id_product_attribute'];
                    $ciklik_attributes['subscription_reference_price'] = Product::getPriceStatic((int) $product['id_product'], true, (int) $product['id_product_attribute'], 6, null, false, false);
                    $ciklik_attributes['frequency_id_attribute'] = (int) Configuration::get(self::CONFIG_DEFAULT_SUBSCRIPTION_ATTRIBUTE_ID);

                    $attribute = CiklikCombination::getOne(
                        (int) $product['id_product'],
                        $ciklik_attributes['frequency_id_attribute'],
                        $constraint_attributes_ids
                    );

                    if (!is_array($attribute) || !(int) $attribute['id_product_attribute']) {
                        return [];
                    }

                    $ciklik_attributes['id_product_attribute'] = (int) $attribute['id_product_attribute'];

                    if (Tools::getValue('action') === 'refresh') {
                        if ((bool) Configuration::get(self::CONFIG_DELEGATE_OPTIONS_DISPLAY) && Tools::getValue('ciklik')) {
                            $ciklik_attributes['selected'] = true;
                            $ciklik_attributes['current_id_product_attribute'] = $ciklik_attributes['id_product_attribute'];
                        } else {
                            $ciklik_attributes['selected'] = false;
                            $ciklik_attributes['current_id_product_attribute'] = $ciklik_attributes['reference_id_product_attribute'];
                        }
                    }
                } elseif ((int) $purchase_type_attribute['id_attribute'] === (int) Configuration::get(self::CONFIG_SUBSCRIPTION_ATTRIBUTE_ID)) {
                    $ciklik_attributes['frequency_id_attribute'] = (int) $frequency_attribute['id_attribute'];
                    $ciklik_attributes['enabled'] = true;
                    $ciklik_attributes['selected'] = true;
                    $ciklik_attributes['id_product_attribute'] = (int) $product['id_product_attribute'];
                    $ciklik_attributes['current_id_product_attribute'] = $ciklik_attributes['id_product_attribute'];

                    $attribute = CiklikCombination::getOne(
                        (int) $product['id_product'],
                        (int) Configuration::get(self::CONFIG_ONEOFF_ATTRIBUTE_ID),
                        $constraint_attributes_ids
                    );

                    if (!is_array($attribute) || !(int) $attribute['id_product_attribute']) {
                        return [];
                    }

                    $ciklik_attributes['reference_id_product_attribute'] = (int) $attribute['id_product_attribute'];
                    $ciklik_attributes['subscription_reference_price'] = Product::getPriceStatic((int) $product['id_product'], true, $ciklik_attributes['reference_id_product_attribute'], 6, null, false, false);

                    if (Tools::getValue('action') === 'refresh') {
                        if ((bool) Configuration::get(self::CONFIG_DELEGATE_OPTIONS_DISPLAY) && !Tools::getValue('ciklik')) {
                            $ciklik_attributes['selected'] = false;
                            $ciklik_attributes['current_id_product_attribute'] = $ciklik_attributes['reference_id_product_attribute'];
                        } else {
                            $ciklik_attributes['selected'] = true;
                            $ciklik_attributes['current_id_product_attribute'] = $ciklik_attributes['id_product_attribute'];
                        }
                    }
                } else {
                    return [];
                }

                $ciklik_attributes['subscription_price'] = Product::getPriceStatic((int) $product['id_product'], true, $ciklik_attributes['id_product_attribute']);
                $ciklik_attributes['discount_percentage'] = $ciklik_attributes['subscription_reference_price'] > 0
                    ? floor((($ciklik_attributes['subscription_reference_price'] - $ciklik_attributes['subscription_price']) / $ciklik_attributes['subscription_reference_price']) * 100)
                    : 0;
            }
        }

        return $ciklik_attributes;
    }

    /**
     * Vérifie si la devise est autorisée dans les préférences de paiement
     *
     * @param Cart $cart
     *
     * @return bool
     */
    private function checkCurrency(Cart $cart)
    {
        $currency_order = new Currency($cart->id_currency);
        /** @var array $currencies_module */
        $currencies_module = $this->getCurrency($cart->id_currency);

        if (empty($currencies_module)) {
            return false;
        }

        foreach ($currencies_module as $currency_module) {
            if ($currency_order->id == $currency_module['id_currency']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Vérifie si le produit dans les paramètres est le produit actuellement affiché
     * Compatible PS 1.7, 8 et 9 (structure de $product différente selon les versions)
     *
     * @param array|object $product Données du produit depuis les paramètres du hook
     *
     * @return bool
     */
    private function isCurrentProduct($product)
    {
        // Récupère l'ID du produit principal depuis le controller
        if (!$this->context->controller instanceof ProductController) {
            return false;
        }

        $controllerProduct = $this->context->controller->getProduct();
        if (!$controllerProduct || !$controllerProduct->id) {
            return false;
        }

        $currentProductId = (int) $controllerProduct->id;

        // Essaie de récupérer l'ID produit depuis les params selon différentes structures
        // PS 1.7/8 : $product['id_product']
        // PS 9 : peut être $product['id'] ou autre
        $paramProductId = null;

        if (is_array($product)) {
            if (isset($product['id_product'])) {
                $paramProductId = (int) $product['id_product'];
            } elseif (isset($product['id'])) {
                $paramProductId = (int) $product['id'];
            }
        } elseif (is_object($product)) {
            if (isset($product->id_product)) {
                $paramProductId = (int) $product->id_product;
            } elseif (isset($product->id)) {
                $paramProductId = (int) $product->id;
            }
        }

        if (null === $paramProductId) {
            return false;
        }

        return $currentProductId === $paramProductId;
    }

    /**
     * @return Monolog\Logger
     */
    public function getLogger()
    {
        if (null !== $this->logger) {
            return $this->logger;
        }

        $this->logger = PrestaShop\Module\Ciklik\Factory\CiklikLogger::create();

        return $this->logger;
    }

    public function getService($serviceName)
    {
        return $this->container->getService($serviceName);
    }

    public function hookDisplayAdminProductsExtra($params)
    {
        $idProduct = (int) $params['id_product'];

        if (!Configuration::get(self::CONFIG_USE_FREQUENCY_MODE)) {
            return $idProduct ? $this->renderProductTransformPanel($idProduct) : '';
        }

        $frequencies = CiklikFrequency::getFrequenciesForFrequencyMode();

        // Récupère les fréquences sélectionnées pour ce produit
        $query = new DbQuery();
        $query->select('id_frequency');
        $query->from('ciklik_product_frequency');
        $query->where('id_product = ' . $idProduct);
        $selectedFrequencies = Db::getInstance()->executeS($query);
        $selectedFrequencies = array_column($selectedFrequencies, 'id_frequency');

        // Trier par type d'intervalle puis par interval_count
        $intervalOrder = ['day' => 1, 'week' => 2, 'month' => 3, 'year' => 4];
        usort($frequencies, function ($a, $b) use ($intervalOrder) {
            $orderA = isset($intervalOrder[$a['interval']]) ? $intervalOrder[$a['interval']] : 99;
            $orderB = isset($intervalOrder[$b['interval']]) ? $intervalOrder[$b['interval']] : 99;
            if ($orderA !== $orderB) {
                return $orderA - $orderB;
            }

            return (int) $a['interval_count'] - (int) $b['interval_count'];
        });

        // Enrichir chaque fréquence et regrouper par intervalle
        $intervalLabels = [
            'day' => $this->l('Daily'),
            'week' => $this->l('Weekly'),
            'month' => $this->l('Monthly'),
            'year' => $this->l('Yearly'),
        ];

        $groupedFrequencies = [];
        foreach ($frequencies as &$frequency) {
            $frequency['description'] = $this->buildFrequencyDescription(
                $frequency['interval'],
                (int) $frequency['interval_count']
            );

            $interval = $frequency['interval'];
            if (!isset($groupedFrequencies[$interval])) {
                $groupedFrequencies[$interval] = [
                    'label' => isset($intervalLabels[$interval]) ? $intervalLabels[$interval] : ucfirst($interval),
                    'frequencies' => [],
                ];
            }
            $groupedFrequencies[$interval]['frequencies'][] = $frequency;
        }
        unset($frequency);

        $this->context->smarty->assign([
            'ciklik_subscription_enabled' => SubscriptionHelper::isSubscriptionEnabled($idProduct),
            'grouped_frequencies' => $groupedFrequencies,
            'selected_frequencies' => $selectedFrequencies,
            'has_frequencies' => !empty($frequencies),
            'admin_frequencies_link' => $this->context->link->getAdminLink('AdminCiklikFrequencies'),
            'currency_sign' => $this->context->currency->sign,
            'selected_count' => count($selectedFrequencies),
            'total_count' => count($frequencies),
            'group_count' => count($groupedFrequencies),
        ]);

        return $this->display(__FILE__, 'views/templates/admin/product_subscription_tab.tpl');
    }

    /**
     * Panneau « Transformer en abonnement » de la fiche produit (mode déclinaisons)
     *
     * @param int $idProduct
     *
     * @return string
     */
    private function renderProductTransformPanel($idProduct)
    {
        // Onglet caché absent (fichiers copiés sans la mise à jour du module) : les actions échoueraient
        if (!Tab::getIdFromClassName('AdminCiklikProductTransform')) {
            return '';
        }

        try {
            $state = CiklikSubscriptionTransformer::getState($idProduct, (int) $this->context->language->id);

            $refusals = [
                'incomplete_config' => $this->l('The Ciklik attribute groups or attributes are missing: check the module settings.'),
                'pack' => $this->l('Packs cannot be transformed.'),
                'virtual' => $this->l('Virtual products cannot be transformed.'),
                'advanced_stock' => $this->l('Products using advanced stock management cannot be transformed.'),
            ];

            $this->context->smarty->assign([
                'ciklik_transform' => $state,
                'ciklik_transform_refusal' => isset($refusals[$state['refusal']]) ? $refusals[$state['refusal']] : '',
                'ciklik_transform_url' => $this->context->link->getAdminLink('AdminCiklikProductTransform'),
                'ciklik_transform_js' => $this->getPathUri() . 'views/js/admin-product-transform.js?v=' . self::VERSION,
                'ciklik_id_product' => $idProduct,
            ]);

            return $this->display(__FILE__, 'views/templates/admin/product_transform_panel.tpl');
        } catch (DomainException $e) {
            return '';
        } catch (Throwable $e) {
            // Jamais d'erreur dans la fiche produit à cause du panneau
            PrestaShopLogger::addLog('Ciklik - panneau de transformation du produit ' . $idProduct . ' : ' . $e->getMessage(), 3);

            return '';
        }
    }

    /**
     * Construit une description lisible pour un intervalle de fréquence
     *
     * @param string $interval Type d'intervalle (day, week, month, year)
     * @param int $intervalCount Nombre d'intervalles
     *
     * @return string Description lisible
     */
    private function buildFrequencyDescription($interval, $intervalCount)
    {
        $units = [
            'day' => [$this->l('day'), $this->l('days')],
            'week' => [$this->l('week'), $this->l('weeks')],
            'month' => [$this->l('month'), $this->l('months')],
            'year' => [$this->l('year'), $this->l('years')],
        ];

        if (!isset($units[$interval])) {
            return '';
        }

        $unit = $units[$interval][$intervalCount > 1 ? 1 : 0];

        if ($intervalCount === 1) {
            return sprintf($this->l('Every %s'), $unit);
        }

        return sprintf($this->l('Every %d %s'), $intervalCount, $unit);
    }

    public function hookActionProductUpdate($params)
    {
        if (!Configuration::get(self::CONFIG_USE_FREQUENCY_MODE)) {
            return;
        }

        $this->saveProductFrequencies((int) $params['id_product']);
    }

    public function hookActionCartUpdateQuantityBefore($params)
    {
        if (!Configuration::get(self::CONFIG_USE_FREQUENCY_MODE)) {
            return;
        }

        // Les paramètres sont différents dans ce hook
        $idProduct = (int) $params['product']->id;
        $idProductAttribute = (int) $params['id_product_attribute'];
        $cart = $params['cart'];

        // Cadeau d'une règle panier, ajouté ou retiré pendant la même requête :
        // il ne reçoit jamais la fréquence et ne touche pas à celle du client
        $postedProductId = Tools::getIsset('id_product') ? (int) Tools::getValue('id_product') : null;
        if (!CartFrequencyTarget::isChosenProduct($idProduct, $postedProductId)) {
            return;
        }

        // Distinguer présence vs absence du champ ciklik_frequency dans le POST :
        //  - absent : modification de quantité depuis la page panier (pas d'accès au
        //    sélecteur Ciklik). On préserve la fréquence existante sauf si la ligne est
        //    retirée du panier (quantité finale ≤ 0). Sans cette garde, un +1/-1 depuis
        //    le panier supprimait silencieusement l'abonnement du client.
        //  - présent, valeur "0" : choix explicite « Achat unique » depuis la fiche → nettoyage.
        //  - présent, valeur > 0 : nouvelle fréquence à sauvegarder (logique en-dessous).
        if (!Tools::getIsset('ciklik_frequency')) {
            if ($this->computeFinalCartQuantity($cart, $idProduct, $idProductAttribute, $params) <= 0) {
                CiklikItemFrequency::deleteByCartAndProduct($cart->id, $idProduct);
                CiklikSpecificPrice::remove($idProduct, $idProductAttribute, $cart->id);
            }

            return;
        }

        $selectedFrequency = Tools::getValue('ciklik_frequency');

        if (!$selectedFrequency) {
            CiklikItemFrequency::deleteByCartAndProduct($cart->id, $idProduct);
            CiklikSpecificPrice::remove($idProduct, $idProductAttribute, $cart->id);

            return;
        }

        // Récupère les informations de la fréquence pour calculer la réduction
        $frequency = CiklikFrequency::getFrequencyById($selectedFrequency);

        if ($frequency) {
            // Supprimer les anciens prix spécifiques pour ce produit/panier
            CiklikSpecificPrice::remove($idProduct, $idProductAttribute, $cart->id);

            // Si une réduction est définie, crée un nouveau prix spécifique en utilisant le manager
            if ($frequency['discount_percent'] > 0 || $frequency['discount_price'] > 0) {
                CiklikSpecificPrice::createForFrequency(
                    $idProduct,
                    $idProductAttribute,
                    $cart,
                    $frequency
                );
            }

            // Utilise la nouvelle classe CiklikItemFrequency pour stocker la fréquence
            try {
                CiklikItemFrequency::save(
                    (int) $cart->id,
                    (int) $selectedFrequency,
                    (int) $idProduct,
                    (int) $idProductAttribute,
                    $cart->id_customer ? (int) $cart->id_customer : null,
                    !$cart->id_customer ? (int) $cart->id_guest : null
                );
            } catch (Exception $e) {
                PrestaShopLogger::addLog(
                    'Error storing frequency data: ' . $e->getMessage(),
                    3,
                    null,
                    'ciklik',
                    $idProduct
                );
            }
        }
    }

    /**
     * Calcule la quantité finale d'une ligne panier après l'opération courante.
     * Le hook actionCartUpdateQuantityBefore reçoit un delta ou un absolu selon
     * l'opérateur ; on rejoue la même logique sur la quantité actuelle de la ligne
     * pour savoir si elle sera retirée du panier.
     *
     * @param Cart $cart
     * @param int $idProduct
     * @param int $idProductAttribute
     * @param array $params Paramètres du hook (operator, quantity)
     *
     * @return int Quantité finale prévue pour la ligne (peut être <= 0 si retrait)
     */
    private function computeFinalCartQuantity(Cart $cart, $idProduct, $idProductAttribute, array $params)
    {
        $currentQty = 0;
        foreach ($cart->getProducts() as $cartProduct) {
            if ((int) $cartProduct['id_product'] === (int) $idProduct
                && (int) $cartProduct['id_product_attribute'] === (int) $idProductAttribute) {
                $currentQty = (int) $cartProduct['cart_quantity'];
                break;
            }
        }

        $operator = isset($params['operator']) ? $params['operator'] : 'up';
        $qtyArg = (int) $params['quantity'];

        if ($operator === 'up') {
            return $currentQty + $qtyArg;
        }
        if ($operator === 'down') {
            return $currentQty - $qtyArg;
        }

        return $qtyArg;
    }

    public function hookDisplayShoppingCart($params)
    {
        if (!Configuration::get(self::CONFIG_USE_FREQUENCY_MODE)) {
            return '';
        }

        $cart = $this->context->cart;

        $query = new DbQuery();
        $query->select('cif.product_id, cf.name');
        $query->from('ciklik_items_frequency', 'cif');
        $query->innerJoin('ciklik_frequency', 'cf', 'cf.id_frequency = cif.frequency_id');
        $query->where('cif.cart_id = ' . (int) $cart->id);
        $results = Db::getInstance()->executeS($query);

        $subscriptionInfos = [];
        if ($results) {
            foreach ($results as $row) {
                $subscriptionInfos[$row['product_id']] = $row['name'];
            }
        }

        if (empty($subscriptionInfos)) {
            return '';
        }

        $this->context->smarty->assign([
            'subscription_infos' => $subscriptionInfos,
        ]);

        return $this->display(__FILE__, 'views/templates/hook/displayShoppingCart.tpl');
    }

    /**
     * Hook displayShoppingCartFooter, sous la liste des produits du panier.
     *
     * Affiche d'abord, tous modes confondus, l'avertissement de paiement en
     * attente du client connecté quand le panier contient un abonnement.
     *
     * Puis, en mode fréquence, une mention légale de récurrence et, en option,
     * deux avertissements : panier mixte (abonnement + achat unique) et
     * fréquences d'abonnement différentes. Tous les textes et les activations
     * sont configurables en back-office (voir AdminConfigureCiklikController).
     *
     * @param array $params
     *
     * @return string HTML rendu ou chaîne vide si non applicable
     */
    public function hookDisplayShoppingCartFooter($params)
    {
        $cart = $this->context->cart;

        if (!Validate::isLoadedObject($cart)) {
            return '';
        }

        $pendingPaymentWarning = CiklikSubscribable::cartHasSubscribable($cart) ? $this->renderPendingPaymentWarning() : '';

        return $pendingPaymentWarning . $this->renderCartFooterRecap($cart);
    }

    /**
     * Récap du pied de panier (mode fréquence uniquement) : mention de
     * récurrence et avertissements configurés en back-office.
     *
     * @param Cart $cart
     *
     * @return string HTML rendu ou chaîne vide si non applicable
     */
    private function renderCartFooterRecap(Cart $cart)
    {
        if (!Configuration::get(self::CONFIG_USE_FREQUENCY_MODE)
            || !Configuration::get(self::CONFIG_CART_FOOTER_ENABLED)) {
            return '';
        }

        $idLang = (int) $this->context->language->id;

        // Produits réellement présents au panier. Sert à écarter les lignes de
        // fréquence orphelines : la suppression d'une ligne panier via l'icône
        // poubelle passe par Cart::deleteProduct(), qui ne déclenche pas
        // actionCartUpdateQuantityBefore, donc ne nettoie pas ciklik_items_frequency.
        $cartProductIds = [];
        foreach ($cart->getProducts() as $product) {
            $cartProductIds[(int) $product['id_product']] = true;
        }

        if (empty($cartProductIds)) {
            return '';
        }

        // Fréquences enregistrées pour ce panier, restreintes aux produits présents.
        // Déduplication sur frequency_id : le nom est un libellé éditable en BO,
        // deux fréquences distinctes peuvent le partager.
        $subscriptionProductIds = [];
        $frequencyIds = [];
        foreach (CiklikItemFrequency::getByCart((int) $cart->id) as $row) {
            if (!isset($cartProductIds[(int) $row['product_id']])) {
                continue;
            }
            $subscriptionProductIds[(int) $row['product_id']] = true;
            $frequencyIds[(int) $row['frequency_id']] = true;
        }

        // Aucun abonnement au panier : rien à afficher
        if (empty($subscriptionProductIds)) {
            return '';
        }

        // Panier mixte : au moins un produit sans abonnement
        $hasNoSubscription = count(array_diff_key($cartProductIds, $subscriptionProductIds)) > 0;

        $alertMixed = (bool) Configuration::get(self::CONFIG_CART_ALERT_MIXED_ENABLED) && $hasNoSubscription;
        $alertFrequencies = (bool) Configuration::get(self::CONFIG_CART_ALERT_FREQ_ENABLED) && count($frequencyIds) > 1;

        $this->context->smarty->assign([
            'ciklik_footer_message' => $this->purifyCartFooterMessage(Configuration::get(self::CONFIG_CART_FOOTER_MESSAGE, $idLang)),
            'ciklik_alert_mixed' => $alertMixed,
            'ciklik_alert_mixed_message' => $this->purifyCartFooterMessage(Configuration::get(self::CONFIG_CART_ALERT_MIXED_MESSAGE, $idLang)),
            'ciklik_alert_frequencies' => $alertFrequencies,
            'ciklik_alert_frequencies_message' => $this->purifyCartFooterMessage(Configuration::get(self::CONFIG_CART_ALERT_FREQ_MESSAGE, $idLang)),
        ]);

        return $this->display(__FILE__, 'views/templates/hook/displayShoppingCartFooter.tpl');
    }

    /**
     * Purifie un message HTML configuré en BO avant rendu front : le template
     * l'affiche en nofilter pour autoriser le HTML simple (lien vers les CGV),
     * la purification neutralise scripts et gestionnaires d'événements quel que
     * soit le profil BO qui a saisi la valeur.
     *
     * @param string|false $message Valeur de Configuration::get (false si non définie)
     *
     * @return string
     */
    private function purifyCartFooterMessage($message)
    {
        if (!$message) {
            return '';
        }

        return Tools::purifyHTML($message);
    }

    /**
     * Hook displayCartExtraProductInfo (PrestaShop 8.2+)
     *
     * Affiche le type d'achat et, le cas échéant, la fréquence sur la ligne
     * produit du récap panier. N'agit qu'en mode fréquence et seulement pour
     * les produits réellement subscribables (ayant au moins une fréquence
     * rattachée via ciklik_product_frequency).
     *
     * Le hook est appelé une fois par ligne panier : les lookups BDD sont
     * mutualisés par panier via {@see Ciklik::loadCartExtraInfoCache()} pour
     * éviter un N+1 sur les paniers volumineux.
     *
     * @param array $params Doit contenir 'product' (objet présenté par le panier)
     *
     * @return string HTML rendu ou chaîne vide si non applicable
     */
    public function hookDisplayCartExtraProductInfo(array $params)
    {
        if (!Configuration::get(self::CONFIG_USE_FREQUENCY_MODE)) {
            return '';
        }

        if (empty($params['product'])) {
            return '';
        }

        $product = $params['product'];
        $idProduct = (int) (is_array($product) ? ($product['id_product'] ?? 0) : ($product->id_product ?? 0));
        // Conservé pour exposition au template (utile aux thèmes qui surchargent le rendu)
        $idProductAttribute = (int) (is_array($product)
            ? ($product['id_product_attribute'] ?? 0)
            : ($product->id_product_attribute ?? 0));

        if ($idProduct <= 0) {
            return '';
        }

        $cart = $this->context->cart;
        if (!$cart || !$cart->id) {
            return '';
        }

        $cache = $this->loadCartExtraInfoCache((int) $cart->id);

        // N'affiche rien sur les produits non subscribables : pas d'option d'abonnement disponible
        if (!isset($cache['subscribable'][$idProduct])) {
            return '';
        }

        $purchaseType = 'one_off';
        $frequencyName = null;

        if (isset($cache['frequencies'][$idProduct])) {
            $purchaseType = 'subscription';
            if (!empty($cache['frequencies'][$idProduct]['name'])) {
                $frequencyName = $cache['frequencies'][$idProduct]['name'];
            }
        }

        $this->context->smarty->assign([
            'purchase_type' => $purchaseType,
            'frequency_name' => $frequencyName,
            'id_product' => $idProduct,
            'id_product_attribute' => $idProductAttribute,
            // Donnée brute exposée volontairement pour permettre aux surcharges
            // de template (thème) d'accéder à des champs additionnels
            'product' => $product,
        ]);

        return $this->display(__FILE__, 'views/templates/hook/displayCartExtraProductInfo.tpl');
    }

    /**
     * Charge en mémoire les infos nécessaires au rendu de displayCartExtraProductInfo
     * pour un panier donné, en deux requêtes maximum par panier.
     *
     * @param int $cartId
     *
     * @return array{subscribable: array<int, true>, frequencies: array<int, array>}
     */
    private function loadCartExtraInfoCache(int $cartId): array
    {
        if (isset($this->cartExtraInfoCache[$cartId])) {
            return $this->cartExtraInfoCache[$cartId];
        }

        $cache = [
            'subscribable' => [],
            'frequencies' => [],
        ];

        // Récupère les IDs produits du panier en cours (déjà chargés en mémoire par PS).
        // Cast explicite : Cart->id revient en string sur les ObjectModel chargés en BDD,
        // une comparaison stricte === contre un int casserait le match.
        $productIds = [];
        $cart = $this->context->cart;
        if ($cart && (int) $cart->id === $cartId) {
            foreach ($cart->getProducts() as $cartProduct) {
                $productIds[(int) $cartProduct['id_product']] = true;
            }
        }

        if (empty($productIds)) {
            $this->cartExtraInfoCache[$cartId] = $cache;

            return $cache;
        }

        $idsList = implode(',', array_keys($productIds));

        // Une seule requête pour la liste des produits subscribables présents
        $subscribableQuery = new DbQuery();
        $subscribableQuery->select('DISTINCT id_product');
        $subscribableQuery->from('ciklik_product_frequency');
        $subscribableQuery->where('id_product IN (' . $idsList . ')');
        $subscribableRows = Db::getInstance()->executeS($subscribableQuery);
        foreach ((array) $subscribableRows as $row) {
            $cache['subscribable'][(int) $row['id_product']] = true;
        }

        // Une seule requête pour les fréquences réellement sélectionnées dans ce panier
        $frequencyQuery = new DbQuery();
        $frequencyQuery->select('cif.product_id, cf.id_frequency, cf.name');
        $frequencyQuery->from('ciklik_items_frequency', 'cif');
        $frequencyQuery->leftJoin('ciklik_frequency', 'cf', 'cf.id_frequency = cif.frequency_id');
        $frequencyQuery->where('cif.cart_id = ' . (int) $cartId);
        $frequencyRows = Db::getInstance()->executeS($frequencyQuery);
        foreach ((array) $frequencyRows as $row) {
            $cache['frequencies'][(int) $row['product_id']] = $row;
        }

        $this->cartExtraInfoCache[$cartId] = $cache;

        return $cache;
    }

    /** Email d'un client : adresse mémorisée avant l'enregistrement (voir CustomerEmailSync) */
    public function hookActionObjectCustomerUpdateBefore(array $params)
    {
        $this->syncCustomerEmail($params, 'rememberPreviousEmail');
    }

    /** Email d'un client changé dans la boutique : Ciklik prévenu, sans jamais bloquer l'enregistrement */
    public function hookActionObjectCustomerUpdateAfter(array $params)
    {
        $this->syncCustomerEmail($params, 'notifyIfChanged');
    }

    private function syncCustomerEmail(array $params, $method)
    {
        try {
            if (isset($params['object']) && $params['object'] instanceof Customer) {
                self::$customerEmailSync = self::$customerEmailSync ?: new CustomerEmailSync();
                self::$customerEmailSync->$method($params['object']);
            }
        } catch (Throwable $e) {
            // L'enregistrement du client ne dépend jamais de Ciklik
        }
    }

    public function hookActionAuthentication($params)
    {
        if (!Configuration::get(self::CONFIG_USE_FREQUENCY_MODE)) {
            return;
        }

        $customer = $params['customer'];
        $cart = $this->context->cart;

        if (!$cart || !$cart->id) {
            return;
        }

        // Mise à jour des données de fréquence pour le panier actuel
        CiklikItemFrequency::updateCustomerFromGuest(
            (int) $cart->id_guest,
            (int) $customer->id,
            (int) $cart->id
        );

        // Transfert des prix spécifiques de l'invité vers le client connecté
        CiklikSpecificPrice::transferFromGuestToCustomer(
            (int) $cart->id,
            (int) $customer->id
        );
    }

    /**
     * Thèmes construits sur Bootstrap 5 (Hummingbird et dérivés) : attributs data-bs-*, bouton btn-close.
     * Les gabarits du module reçoivent `ciklik_bs5` et adaptent leur balisage, sans changer la logique.
     */
    public function isBootstrap5Theme(): bool
    {
        $theme = $this->context->shop->theme ?? null;
        if ($theme === null) {
            return false;
        }
        $name = strtolower((string) $theme->getName());

        return $name === 'hummingbird' || strpos($name, 'hummingbird') === 0;
    }

    /**
     * Variables de thème partagées par tous les gabarits front du module.
     * Sans type de retour : « : void » n'existe qu'à partir de PHP 7.1, et
     * PHP 7.0 le lit comme une classe « void », d'où une TypeError à chaque
     * appel.
     */
    public function assignThemeVariables()
    {
        $this->context->smarty->assign([
            'ciklik_bs5' => $this->isBootstrap5Theme(),
        ]);
    }

    /**
     * Paiements en attente (renouvellements refusés) des abonnements actifs du
     * client connecté, indexés par uuid d'abonnement : panier, moyen de
     * paiement et contrôleur pendingpayment. Au plus un appel à l'API par
     * requête, limité à 2 secondes ; une erreur vaut « rien à régler », pour ne
     * jamais gêner la commande. Rien pour un invité.
     *
     * @return PendingPaymentData[]
     */
    public function getPendingPayments()
    {
        if (null !== $this->pendingPayments) {
            return $this->pendingPayments;
        }

        $this->pendingPayments = [];

        if (!$this->context->customer->isLogged()) {
            return [];
        }

        $ciklikUuid = (string) (CiklikCustomer::getByIdCustomer((int) $this->context->customer->id)['ciklik_uuid'] ?? '');

        if (!UuidHelper::isValid($ciklikUuid)) {
            return [];
        }

        // Seul appel à l'API pour les paiements en attente : une pause après
        // une erreur de l'API s'ajouterait ici, avant l'appel et dans ses échecs
        try {
            $response = (new Subscription($this->context->link))->indexRaw([
                // L'API renvoie 20 abonnements : les plus récents d'abord
                'query' => ['filter' => ['customer_id' => $ciklikUuid], 'sort' => '-created_at'],
                'timeout' => 2,
                'connect_timeout' => 1,
            ]);
        } catch (Throwable $e) {
            // Connexion impossible : Guzzle 7 lève une exception
            return [];
        }

        if (!empty($response['status'])) {
            $this->pendingPayments = PendingPaymentData::collection($response['body'], $ciklikUuid);
        }

        return $this->pendingPayments;
    }

    /**
     * Données d'affichage des paiements en attente : abonnement, montant dans
     * sa devise et lien vers le contrôleur pendingpayment. Le lien de reprise
     * n'est jamais écrit dans la page.
     *
     * @param PendingPaymentData[] $payments Indexés par uuid d'abonnement
     *
     * @return array
     */
    public function presentPendingPayments(array $payments)
    {
        $presented = [];

        foreach ($payments as $uuid => $payment) {
            $idCurrency = (int) Currency::getIdByIsoCode((string) $payment->currency);

            $presented[$uuid] = [
                'label' => $payment->label,
                'amount' => $idCurrency > 0
                    ? PriceHelper::formatPrice($payment->amount, new Currency($idCurrency))
                    : number_format($payment->amount, 2) . ' ' . $payment->currency,
                'link' => $this->context->link->getModuleLink($this->name, 'pendingpayment', ['uuid' => $uuid], true),
            ];
        }

        return $presented;
    }

    /**
     * Avertissement de paiement en attente, au panier et dans le moyen de
     * paiement. Une erreur n'affiche rien : la commande passe toujours.
     *
     * @return string
     */
    private function renderPendingPaymentWarning()
    {
        try {
            $payments = $this->getPendingPayments();

            if (!$payments) {
                return '';
            }

            $this->context->smarty->assign('ciklik_pending_payments', $this->presentPendingPayments($payments));

            return $this->context->smarty->fetch('module:ciklik/views/templates/hook/displayPendingPayment.tpl');
        } catch (Throwable $e) {
            return '';
        }
    }

    public function hookActionFrontControllerSetMedia($params)
    {
        $this->assignThemeVariables();
        // Charge les assets uniquement sur la page produit et si le mode fréquence est activé
        if ($this->context->controller instanceof ProductController && Configuration::get(self::CONFIG_USE_FREQUENCY_MODE)) {
            // Charge le CSS pour les options d'abonnement
            $this->context->controller->registerStylesheet(
                'ciklik-subscription-options',
                'modules/' . $this->name . '/views/css/subscription-options.css',
                [
                    'media' => 'all',
                    'priority' => 200,
                ]
            );

            // Charge le JavaScript pour les options d'abonnement
            $this->context->controller->registerJavascript(
                'ciklik-subscription-options',
                'modules/' . $this->name . '/views/js/subscription-options.js',
                [
                    'position' => 'bottom',
                    'priority' => 200,
                ]
            );
        }
    }

    /**
     * Hook custom émis par le module avant le rebill (CartGateway::post).
     * Le module l'enregistre pour le rendre disponible aux modules tiers,
     * mais ne le consomme pas lui-même.
     *
     * @param array $params
     */
    public function hookActionCiklikCartBeforeRebill(array $params)
    {
    }
}
