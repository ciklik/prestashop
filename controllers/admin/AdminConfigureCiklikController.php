<?php
/**
 * @author    Metrogeek SAS <support@ciklik.co>
 * @copyright Since 2017 Metrogeek SAS
 * @license   https://opensource.org/license/afl-3-0-php/ Academic Free License (AFL 3.0)
 */

use PrestaShop\Module\Ciklik\Addons\Account;
use PrestaShop\Module\Ciklik\Api\Shop;
use PrestaShop\Module\Ciklik\Data\ShopData;
use PrestaShop\Module\Ciklik\Helpers\AdminActionGuard;
use PrestaShop\Module\Ciklik\Helpers\ModuleConfigDeclaration;
use PrestaShop\Module\Ciklik\Install\Installer;
use PrestaShop\Module\Ciklik\Install\WebservicePermissions;

if (!defined('_PS_VERSION_')) {
    exit;
}

class AdminConfigureCiklikController extends ModuleAdminController
{
    use Account;

    protected $moduleContainer;

    /**
     * Méthode de traduction pour compatibilité PS9
     * En PS9, ModuleAdminController n'a plus la méthode l() directement
     *
     * @param string $string Chaîne à traduire
     * @param string|null $class Nom de la classe (non utilisé, pour compatibilité)
     * @param bool $addslashes Ajouter des slashes
     * @param bool $htmlentities Encoder les entités HTML
     *
     * @return string
     */
    protected function l($string, $class = null, $addslashes = false, $htmlentities = true)
    {
        // Protection si le contexte n'est pas encore prêt lors de l'initialisation
        try {
            if (!$this->module) {
                return $string;
            }

            // Attention : Module::l() a pour signature l($string, $specific, $locale).
            // Passer $addslashes/$htmlentities ici provoque "The locale is invalid" en PS 8+.
            return $this->module->l($string, 'AdminConfigureCiklikController');
        } catch (Exception $e) {
            return $string;
        }
    }

    public function __construct()
    {
        $this->bootstrap = true;
        $this->className = 'Configuration';
        $this->table = 'configuration';
        $this->page_header_toolbar_title = 'Ciklik';

        parent::__construct();
    }

    /**
     * Initialisation du controller
     * Les champs de formulaire sont définis ici car le contexte langue
     * est correctement initialisé après parent::init()
     */
    public function init()
    {
        parent::init();

        if (empty(Currency::checkPaymentCurrencies($this->module->id))) {
            $this->warnings[] = $this->l('No currency has been set for this module.');
        }

        $attributes_groups = AttributeGroup::getAttributesGroups((int) Configuration::get('PS_LANG_DEFAULT'));
        $product_suffixes = json_decode(Configuration::get(Ciklik::CONFIG_PRODUCT_NAME_SUFFIXES), JSON_OBJECT_AS_ARRAY);
        $product_suffixes_choices = [];
        $product_suffixes_values = [];

        // PS Accounts n'est pas encore compatible PS9 - on désactive temporairement
        if (version_compare(_PS_VERSION_, '9.0.0', '<')) {
            try {
                Account::injectAccount($this, $this->context);
            } catch (Exception $e) {
                // Silently fail si PS Accounts n'est pas disponible
            }
        }

        foreach ($attributes_groups as $group) {
            $product_suffixes_choices[$group['id_attribute_group']] = $group['name'];
            $product_suffixes_values[$group['id_attribute_group']] = in_array($group['id_attribute_group'], $product_suffixes === null ? [] : $product_suffixes);
        }

        if (version_compare(_PS_VERSION_, '8.0.0', '<')) {
            $this->fields_options = $this->get17Fields($attributes_groups);
        } else {
            $this->fields_options = $this->get18Fields($attributes_groups, $product_suffixes_values, $product_suffixes_choices);
        }

        // Bloc « Récap panier » (hook displayShoppingCartFooter), commun PS 1.7 / 8 / 9.
        // Masqué hors mode fréquence : le hook ne rend rien dans ce cas (même
        // logique de visibilité que l'onglet AdminCiklikFrequencies).
        if (Configuration::get(Ciklik::CONFIG_USE_FREQUENCY_MODE)) {
            $this->fields_options['ciklik_cart_footer'] = $this->getCartFooterOptionsBlock();
        }

        // Bloc « Points relais », commun PS 1.7 / 8 / 9 : seulement quand le
        // module Chronopost est installé, seul transporteur concerné
        if (Module::isInstalled('chronopost')) {
            $this->fields_options['ciklik_relay_search'] = $this->getRelaySearchOptionsBlock();
        }
    }

    /**
     * Options de la recherche de points relais par adresse (espace client et
     * back-office) propres à un transporteur.
     *
     * @return array
     */
    public function getRelaySearchOptionsBlock()
    {
        return [
            'title' => $this->l('Pickup points'),
            'icon' => 'icon-map-marker',
            'fields' => [
                Ciklik::CONFIG_CHRONOPOST_SEARCH_ENABLED => [
                    'type' => 'bool',
                    'title' => $this->l('Chronopost pickup point search'),
                    'desc' => $this->l('Lets customers and employees search Chronopost pickup points by address, with the contract set up in the Chronopost module (not available for small business accounts). When disabled, only pickup points already used by the customer are offered.'),
                    'validation' => 'isBool',
                    'cast' => 'intval',
                    'required' => false,
                ],
            ],
            'submit' => [
                'title' => $this->l('Save'),
            ],
        ];
    }

    /**
     * Options du récap panier (mention légale + avertissements) rendues sous le
     * panier via le hook displayShoppingCartFooter, en mode fréquence.
     *
     * @return array
     */
    public function getCartFooterOptionsBlock()
    {
        return [
            'title' => $this->l('Cart footer (frequency mode)'),
            'icon' => 'icon-shopping-cart',
            'fields' => [
                Ciklik::CONFIG_CART_FOOTER_ENABLED => [
                    'type' => 'bool',
                    'title' => $this->l('Show cart footer'),
                    'desc' => $this->l('Displays a recurring-payment legal notice below the cart summary. Frequency mode only.'),
                    'validation' => 'isBool',
                    'cast' => 'intval',
                    'required' => false,
                ],
                Ciklik::CONFIG_CART_FOOTER_MESSAGE => [
                    'type' => 'textarea',
                    'lang' => true,
                    'cols' => 60,
                    'rows' => 4,
                    'title' => $this->l('Legal notice'),
                    'desc' => $this->l('Leave empty to use the default translated text. Basic HTML is allowed (e.g. a link to your terms).'),
                    'validation' => 'isCleanHtml',
                    'cast' => 'strval',
                ],
                Ciklik::CONFIG_CART_ALERT_MIXED_ENABLED => [
                    'type' => 'bool',
                    'title' => $this->l('Warn on mixed cart'),
                    'desc' => $this->l('Shows a warning when the cart mixes subscription items and one-time purchases.'),
                    'validation' => 'isBool',
                    'cast' => 'intval',
                    'required' => false,
                ],
                Ciklik::CONFIG_CART_ALERT_MIXED_MESSAGE => [
                    'type' => 'textarea',
                    'lang' => true,
                    'cols' => 60,
                    'rows' => 4,
                    'title' => $this->l('Mixed cart warning text'),
                    'desc' => $this->l('Leave empty to use the default translated text.'),
                    'validation' => 'isCleanHtml',
                    'cast' => 'strval',
                ],
                Ciklik::CONFIG_CART_ALERT_FREQ_ENABLED => [
                    'type' => 'bool',
                    'title' => $this->l('Warn on different frequencies'),
                    'desc' => $this->l('Shows a warning when the cart contains subscriptions with different frequencies.'),
                    'validation' => 'isBool',
                    'cast' => 'intval',
                    'required' => false,
                ],
                Ciklik::CONFIG_CART_ALERT_FREQ_MESSAGE => [
                    'type' => 'textarea',
                    'lang' => true,
                    'cols' => 60,
                    'rows' => 4,
                    'title' => $this->l('Different frequencies warning text'),
                    'desc' => $this->l('Leave empty to use the default translated text.'),
                    'validation' => 'isCleanHtml',
                    'cast' => 'strval',
                ],
            ],
            'submit' => [
                'title' => $this->l('Save'),
            ],
        ];
    }

    public function get17Fields($attributes_groups)
    {
        $available_order_states = self::getCiklikPaidOrderStates((int) Configuration::get('PS_LANG_DEFAULT'));
        $purchase_type_attributes = self::getCiklikAttributes(Ciklik::CONFIG_PURCHASE_TYPE_ATTRIBUTE_GROUP_ID);
        $frequencies_attributes = self::getCiklikAttributes(Ciklik::CONFIG_FREQUENCIES_ATTRIBUTE_GROUP_ID);

        $intervals = [
            ['engagement_interval' => 'month', 'name' => $this->l('Monthly')],
            ['engagement_interval' => 'week', 'name' => $this->l('Weekly')],
            ['engagement_interval' => 'day', 'name' => $this->l('Daily')],
        ];

        $thread_statuses = [
            ['thread_status' => 'open', 'name' => $this->l('Open')],
            ['thread_status' => 'closed', 'name' => $this->l('Closed')],
        ];

        return [
            $this->module->name => [
                'title' => $this->trans('Configuration', [], 'Admin.Global'),
                'fields' => [
                    Ciklik::CONFIG_API_TOKEN => [
                        'type' => 'text',
                        'title' => $this->l('API Token'),
                        'cast' => 'strval',
                        'required' => true,
                    ],
                    Ciklik::CONFIG_MODE => [
                        'type' => 'radio',
                        'title' => $this->l('Mode'),
                        'choices' => [
                            'SANDBOX' => $this->l('Demo'),
                            'LIVE' => $this->l('Production/Dev/Test'),
                        ],
                        'required' => true,
                    ],
                    Ciklik::CONFIG_PURCHASE_TYPE_ATTRIBUTE_GROUP_ID => [
                        'type' => 'select',
                        'title' => $this->l('Purchase type group'),
                        'desc' => $this->l('Attribute group containing purchase type options'),
                        'cast' => 'intval',
                        'identifier' => 'id_attribute_group',
                        'list' => $attributes_groups,
                    ],
                    Ciklik::CONFIG_FREQUENCIES_ATTRIBUTE_GROUP_ID => [
                        'type' => 'select',
                        'title' => $this->l('Frequencies group'),
                        'desc' => $this->l('Attribute group containing subscription frequency options'),
                        'cast' => 'intval',
                        'identifier' => 'id_attribute_group',
                        'list' => $attributes_groups,
                    ],
                    Ciklik::CONFIG_ONEOFF_ATTRIBUTE_ID => [
                        'type' => 'select',
                        'title' => $this->l('One-time purchase attribute'),
                        'cast' => 'intval',
                        'identifier' => 'id_attribute',
                        'list' => $purchase_type_attributes,
                    ],
                    Ciklik::CONFIG_SUBSCRIPTION_ATTRIBUTE_ID => [
                        'type' => 'select',
                        'title' => $this->l('Subscription purchase attribute'),
                        'cast' => 'intval',
                        'identifier' => 'id_attribute',
                        'list' => $purchase_type_attributes,
                    ],
                    Ciklik::CONFIG_DEFAULT_SUBSCRIPTION_ATTRIBUTE_ID => [
                        'type' => 'select',
                        'title' => $this->l('Default subscription'),
                        'desc' => $this->l('Value selected when subscription purchase is activated'),
                        'cast' => 'intval',
                        'identifier' => 'id_attribute',
                        'list' => $frequencies_attributes,
                    ],
                    Ciklik::CONFIG_ORDER_STATE => [
                        'type' => 'select',
                        'title' => $this->l('Order status'),
                        'desc' => $this->l('Status for orders accepted through Ciklik'),
                        'cast' => 'intval',
                        'identifier' => 'id_order_state',
                        'list' => $available_order_states,
                    ],
                    Ciklik::CONFIG_ENABLE_CREATION_ORDER_STATE => [
                        'type' => 'bool',
                        'title' => $this->l('Enable specific status for subscription creation'),
                        'desc' => $this->l('Use a different order status for the first subscription order. Renewals keep the standard status above.'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_CREATION_ORDER_STATE => [
                        'type' => 'select',
                        'title' => $this->l('Subscription creation order status'),
                        'desc' => $this->l('Status applied to the first subscription order only'),
                        'cast' => 'intval',
                        'identifier' => 'id_order_state',
                        'list' => $available_order_states,
                    ],
                    Ciklik::CONFIG_DELEGATE_OPTIONS_DISPLAY => [
                        'type' => 'bool',
                        'title' => $this->l('Delegate options display'),
                        'desc' => $this->l('Subscription options are displayed via a checkbox'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ENABLE_ENGAGEMENT => [
                        'type' => 'bool',
                        'title' => $this->l('Enable commitment'),
                        'desc' => $this->l('This option disables unsubscription during the commitment period'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ENGAGEMENT_INTERVAL => [
                        'type' => 'select',
                        'title' => $this->l('Commitment cycle'),
                        'identifier' => 'engagement_interval',
                        'cast' => 'strval',
                        'list' => $intervals,
                    ],
                    Ciklik::CONFIG_ENGAGEMENT_INTERVAL_COUNT => [
                        'type' => 'select',
                        'title' => $this->l('Number of commitment cycles'),
                        'identifier' => 'engagement_interval_count',
                        'cast' => 'intval',
                        'list' => array_map(function ($value) {
                            return ['engagement_interval_count' => $value, 'name' => $value];
                        }, range(0, 31)),
                    ],
                    Ciklik::CONFIG_ENABLE_CHANGE_INTERVAL => [
                        'type' => 'bool',
                        'title' => $this->l('Frequency modification'),
                        'validation' => 'isBool',
                        'desc' => $this->l('This option disables subscription frequency modification, applied on the next payment date'),
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ALLOW_CHANGE_NEXT_BILLING => [
                        'type' => 'bool',
                        'title' => $this->l('Allow next payment date modification'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ENABLE_SKIP_NEXT_DELIVERY => [
                        'type' => 'bool',
                        'title' => $this->l('Allow skipping the next delivery'),
                        'desc' => $this->l('Lets customers postpone their next delivery by one cycle from their account, without cancelling.'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_DEBUG_LOGS_ENABLED => [
                        'type' => 'bool',
                        'title' => $this->l('Enable debug logs'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ENABLE_CUSTOMER_GROUP_ASSIGNMENT => [
                        'type' => 'bool',
                        'title' => $this->l('Enable customer group assignment'),
                        'desc' => $this->l('This option assigns a customer group based on certain conditions'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_CUSTOMER_GROUP_TO_ASSIGN => [
                        'type' => 'select',
                        'title' => $this->l('Customer group to assign'),
                        'desc' => $this->l('Select the customer group to assign when conditions are met'),
                        'cast' => 'intval',
                        'identifier' => 'id_group',
                        'list' => Group::getGroups(Context::getContext()->language->id),
                    ],
                    Ciklik::CONFIG_ENABLE_UPSELL => [
                        'type' => 'bool',
                        'title' => $this->l('Enable upsell'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                    ],
                    Ciklik::CONFIG_USE_FREQUENCY_MODE => [
                        'type' => 'bool',
                        'title' => $this->l('Use frequency mode'),
                        'desc' => $this->l('Offer subscriptions without using product combinations'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_FREQUENCY_PRICE_BASE => [
                        'type' => 'radio',
                        'title' => $this->l('Frequency discount calculation base'),
                        'desc' => $this->l('Defines the base on which the subscription discount is computed. The "One-time purchase" price displayed on the product page always matches the cart total, regardless of this setting.'),
                        'choices' => [
                            'gross' => $this->l('Gross catalog price — subscription discount does not stack with existing PrestaShop price rules'),
                            'net' => $this->l('Net price after existing price rules — subscription discount stacks with existing promotions'),
                        ],
                        'required' => false,
                        'cast' => 'strval',
                    ],
                    Ciklik::CONFIG_FALLBACK_TO_DEFAULT_ATTRIBUTE => [
                        'type' => 'bool',
                        'title' => $this->l('Fall back to default combination if deleted'),
                        'desc' => $this->l('If a requested combination has been deleted, automatically use the product default combination'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ENABLE_SUBSCRIPTION_CONSENT => [
                        'type' => 'bool',
                        'title' => $this->l('Require subscription consent at checkout'),
                        'desc' => $this->l('Adds a mandatory checkbox at the payment step when the cart contains a subscription. The customer must explicitly acknowledge the automatic renewal before placing the order.'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ENABLE_ORDER_THREAD => [
                        'type' => 'bool',
                        'title' => $this->l('Create customer message thread for orders'),
                        'desc' => $this->l('This option automatically creates a customer message thread with Ciklik information for each order'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ORDER_THREAD_STATUS => [
                        'type' => 'select',
                        'title' => $this->l('Customer message thread status'),
                        'desc' => $this->l('Default status for customer message threads created for Ciklik orders'),
                        'identifier' => 'thread_status',
                        'cast' => 'strval',
                        'list' => $thread_statuses,
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ];
    }

    public function get18Fields($attributes_groups, $product_suffixes_values, $product_suffixes_choices)
    {
        $available_order_states = self::getCiklikPaidOrderStates((int) Configuration::get('PS_LANG_DEFAULT'));
        $purchase_type_attributes = self::getCiklikAttributes(Ciklik::CONFIG_PURCHASE_TYPE_ATTRIBUTE_GROUP_ID);
        $frequencies_attributes = self::getCiklikAttributes(Ciklik::CONFIG_FREQUENCIES_ATTRIBUTE_GROUP_ID);

        $intervals = [
            ['engagement_interval' => 'month', 'name' => $this->l('Monthly')],
            ['engagement_interval' => 'week', 'name' => $this->l('Weekly')],
            ['engagement_interval' => 'day', 'name' => $this->l('Daily')],
        ];

        $thread_statuses = [
            ['thread_status' => 'open', 'name' => $this->l('Open')],
            ['thread_status' => 'closed', 'name' => $this->l('Closed')],
        ];

        return [
            $this->module->name => [
                'title' => $this->trans('Configuration', [], 'Admin.Global'),
                'fields' => [
                    Ciklik::CONFIG_API_TOKEN => [
                        'type' => 'text',
                        'title' => $this->l('API Token'),
                        'cast' => 'strval',
                        'required' => true,
                    ],
                    Ciklik::CONFIG_MODE => [
                        'type' => 'radio',
                        'title' => $this->l('Mode'),
                        'choices' => [
                            'SANDBOX' => $this->l('Demo'),
                            'LIVE' => $this->l('Production/Dev/Test'),
                        ],
                        'required' => true,
                    ],
                    Ciklik::CONFIG_PURCHASE_TYPE_ATTRIBUTE_GROUP_ID => [
                        'type' => 'select',
                        'title' => $this->l('Purchase type group'),
                        'desc' => $this->l('Attribute group containing purchase type options'),
                        'cast' => 'intval',
                        'identifier' => 'id_attribute_group',
                        'list' => $attributes_groups,
                    ],
                    Ciklik::CONFIG_FREQUENCIES_ATTRIBUTE_GROUP_ID => [
                        'type' => 'select',
                        'title' => $this->l('Frequencies group'),
                        'desc' => $this->l('Attribute group containing subscription frequency options'),
                        'cast' => 'intval',
                        'identifier' => 'id_attribute_group',
                        'list' => $attributes_groups,
                    ],
                    Ciklik::CONFIG_ONEOFF_ATTRIBUTE_ID => [
                        'type' => 'select',
                        'title' => $this->l('One-time purchase attribute'),
                        'cast' => 'intval',
                        'identifier' => 'id_attribute',
                        'list' => $purchase_type_attributes,
                    ],
                    Ciklik::CONFIG_SUBSCRIPTION_ATTRIBUTE_ID => [
                        'type' => 'select',
                        'title' => $this->l('Subscription purchase attribute'),
                        'cast' => 'intval',
                        'identifier' => 'id_attribute',
                        'list' => $purchase_type_attributes,
                    ],
                    Ciklik::CONFIG_DEFAULT_SUBSCRIPTION_ATTRIBUTE_ID => [
                        'type' => 'select',
                        'title' => $this->l('Default subscription'),
                        'desc' => $this->l('Value selected when subscription purchase is activated'),
                        'cast' => 'intval',
                        'identifier' => 'id_attribute',
                        'list' => $frequencies_attributes,
                    ],
                    Ciklik::CONFIG_PRODUCT_NAME_SUFFIXES => [
                        'type' => 'checkbox',
                        'title' => $this->l('Product name suffix'),
                        'desc' => $this->l('Combination values added to the name sent to Ciklik'),
                        'show' => true,
                        'multiple' => true,
                        'skip_clean_html' => true,
                        'value_multiple' => $product_suffixes_values,
                        'choices' => $product_suffixes_choices,
                    ],
                    Ciklik::CONFIG_ORDER_STATE => [
                        'type' => 'select',
                        'title' => $this->l('Order status'),
                        'desc' => $this->l('Status for orders accepted through Ciklik'),
                        'cast' => 'intval',
                        'identifier' => 'id_order_state',
                        'list' => $available_order_states,
                    ],
                    Ciklik::CONFIG_ENABLE_CREATION_ORDER_STATE => [
                        'type' => 'bool',
                        'title' => $this->l('Enable specific status for subscription creation'),
                        'desc' => $this->l('Use a different order status for the first subscription order. Renewals keep the standard status above.'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_CREATION_ORDER_STATE => [
                        'type' => 'select',
                        'title' => $this->l('Subscription creation order status'),
                        'desc' => $this->l('Status applied to the first subscription order only'),
                        'cast' => 'intval',
                        'identifier' => 'id_order_state',
                        'list' => $available_order_states,
                    ],
                    Ciklik::CONFIG_DELEGATE_OPTIONS_DISPLAY => [
                        'type' => 'bool',
                        'title' => $this->l('Delegate options display'),
                        'desc' => $this->l('Subscription options are displayed via a checkbox'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ENABLE_ENGAGEMENT => [
                        'type' => 'bool',
                        'title' => $this->l('Enable commitment'),
                        'desc' => $this->l('This option disables unsubscription during the commitment period'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ENGAGEMENT_INTERVAL => [
                        'type' => 'select',
                        'title' => $this->l('Commitment cycle'),
                        'identifier' => 'engagement_interval',
                        'cast' => 'strval',
                        'list' => $intervals,
                    ],
                    Ciklik::CONFIG_ENGAGEMENT_INTERVAL_COUNT => [
                        'type' => 'select',
                        'title' => $this->l('Number of commitment cycles'),
                        'identifier' => 'engagement_interval_count',
                        'cast' => 'intval',
                        'list' => array_map(function ($value) {
                            return ['engagement_interval_count' => $value, 'name' => $value];
                        }, range(0, 31)),
                    ],
                    Ciklik::CONFIG_ENABLE_CHANGE_INTERVAL => [
                        'type' => 'bool',
                        'title' => $this->l('Frequency modification'),
                        'validation' => 'isBool',
                        'desc' => $this->l('This option disables subscription frequency modification, applied on the next payment date'),
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ALLOW_CHANGE_NEXT_BILLING => [
                        'type' => 'bool',
                        'title' => $this->l('Allow next payment date modification'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ENABLE_SKIP_NEXT_DELIVERY => [
                        'type' => 'bool',
                        'title' => $this->l('Allow skipping the next delivery'),
                        'desc' => $this->l('Lets customers postpone their next delivery by one cycle from their account, without cancelling.'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_DEBUG_LOGS_ENABLED => [
                        'type' => 'bool',
                        'title' => $this->l('Enable debug logs'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ENABLE_CUSTOMER_GROUP_ASSIGNMENT => [
                        'type' => 'bool',
                        'title' => $this->l('Enable customer group assignment'),
                        'desc' => $this->l('This option assigns a customer group based on certain conditions'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_CUSTOMER_GROUP_TO_ASSIGN => [
                        'type' => 'select',
                        'title' => $this->l('Customer group to assign'),
                        'desc' => $this->l('Select the customer group to assign when conditions are met'),
                        'cast' => 'intval',
                        'identifier' => 'id_group',
                        'list' => Group::getGroups(Context::getContext()->language->id),
                    ],
                    Ciklik::CONFIG_ENABLE_UPSELL => [
                        'type' => 'bool',
                        'title' => $this->l('Enable upsell'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                    ],
                    Ciklik::CONFIG_USE_FREQUENCY_MODE => [
                        'type' => 'bool',
                        'title' => $this->l('Use frequency mode'),
                        'desc' => $this->l('Offer subscriptions without using product combinations'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_FREQUENCY_PRICE_BASE => [
                        'type' => 'radio',
                        'title' => $this->l('Frequency discount calculation base'),
                        'desc' => $this->l('Defines the base on which the subscription discount is computed. The "One-time purchase" price displayed on the product page always matches the cart total, regardless of this setting.'),
                        'choices' => [
                            'gross' => $this->l('Gross catalog price — subscription discount does not stack with existing PrestaShop price rules'),
                            'net' => $this->l('Net price after existing price rules — subscription discount stacks with existing promotions'),
                        ],
                        'required' => false,
                        'cast' => 'strval',
                    ],
                    Ciklik::CONFIG_FALLBACK_TO_DEFAULT_ATTRIBUTE => [
                        'type' => 'bool',
                        'title' => $this->l('Fall back to default combination if deleted'),
                        'desc' => $this->l('If a requested combination has been deleted, automatically use the product default combination'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ENABLE_SUBSCRIPTION_CONSENT => [
                        'type' => 'bool',
                        'title' => $this->l('Require subscription consent at checkout'),
                        'desc' => $this->l('Adds a mandatory checkbox at the payment step when the cart contains a subscription. The customer must explicitly acknowledge the automatic renewal before placing the order.'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ENABLE_ORDER_THREAD => [
                        'type' => 'bool',
                        'title' => $this->l('Create customer message thread for orders'),
                        'desc' => $this->l('This option automatically creates a customer message thread with Ciklik information for each order'),
                        'validation' => 'isBool',
                        'cast' => 'intval',
                        'required' => false,
                    ],
                    Ciklik::CONFIG_ORDER_THREAD_STATUS => [
                        'type' => 'select',
                        'title' => $this->l('Customer message thread status'),
                        'desc' => $this->l('Default status for customer message threads created for Ciklik orders'),
                        'identifier' => 'thread_status',
                        'cast' => 'strval',
                        'list' => $thread_statuses,
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ];
    }

    /**
     * Seul l'enregistrement des options passe, avec le droit de modification.
     * Les actions héritées sur ps_configuration (ajout, modification,
     * suppression de ligne) n'ont aucun usage sur cet écran.
     */
    public function initProcess()
    {
        parent::initProcess();

        if (!AdminActionGuard::isAllowed($this->action, ['update_options' => 'edit'], [$this, 'access'])) {
            $this->action = null;
            $this->errors[] = $this->l('You do not have permission to edit this.');
        }
    }

    /**
     * Enregistrement des options, appel à Ciklik compris, réservé au droit de modification
     */
    protected function processUpdateOptions()
    {
        if (!$this->access('edit')) {
            $this->errors[] = $this->l('You do not have permission to edit this.');

            return;
        }

        parent::processUpdateOptions();
    }

    protected function updateOptionCiklikProductNameSuffixes($values)
    {
        // Si $values n'est pas un tableau ou est vide, on le met à vide
        if (!is_array($values) || empty($values)) {
            $values = [];
        } else {
            // Filtrer pour ne garder que les entiers valides (ex. [3, 'foo', 4] => [3, 4])
            $values = array_filter($values, function ($val) {
                return is_numeric($val) && (int) $val > 0;
            });
        }

        // Stocker le tableau JSON directement
        Configuration::updateValue(Ciklik::CONFIG_PRODUCT_NAME_SUFFIXES, json_encode($values));
    }

    /**
     * Traite les données après la soumission du formulaire
     * Met à jour la visibilité de l'onglet des fréquences si le mode fréquence change
     * et s'assure que tous les onglets sont créés
     *
     * @return void
     */
    public function postProcess()
    {
        parent::postProcess();

        // S'assurer que tous les onglets d'administration sont installés/mis à jour
        // Cette méthode est idempotente et créera les onglets s'ils n'existent pas
        $installer = new Installer();
        $installer->installAdminTabs($this->module);

        // Mettre à jour la visibilité de l'onglet des fréquences lorsque le mode fréquence change
        $installer->updateFrequenciesTabVisibility();

        // Vider le cache pour que les nouveaux onglets apparaissent immédiatement
        if (class_exists('Tools')) {
            Tools::clearSmartyCache();
            Tools::clearCache();
        }

        // Forcer la reconstruction du cache des menus si la méthode existe
        if (method_exists('Tab', 'resetStaticCache')) {
            Tab::resetStaticCache();
        }

        // Signaler à la plateforme Ciklik que le module supporte le fingerprint JSON, et lui déclarer la configuration
        // enregistrée. Uniquement lors de la soumission du formulaire (pas au chargement de la page)
        // Employé autorisé à modifier la configuration, enregistrement accepté (pas d'adresse refusée par Ciklik)
        if (Tools::isSubmit('submitOptionsconfiguration') && $this->access('edit') && empty($this->errors)) {
            // Rattrapage du droit combinations si le script de mise à jour 1.29.0 n'a pas tourné (idempotent)
            $webserviceCombinations = false;
            try {
                $webserviceCombinations = WebservicePermissions::ensureCombinations();
            } catch (Throwable $e) {
                PrestaShopLogger::addLog('Ciklik configuration - droit combinations : ' . $e->getMessage(), 2);
            }

            $token = Configuration::get(Ciklik::CONFIG_API_TOKEN);
            if (!empty($token)) {
                try {
                    (new Shop($this->context->link))->metadata(array_merge([
                        'supports_json_fingerprint' => '1',
                        'supports_payment_updates' => '1',
                        'module_version' => Ciklik::VERSION,
                    ], ModuleConfigDeclaration::metadata($webserviceCombinations)));
                } catch (Throwable $e) {
                    // Ne pas bloquer la sauvegarde si l'appel échoue
                    PrestaShopLogger::addLog('Ciklik configuration - déclaration à Ciklik : ' . $e->getMessage(), 2);
                }
            }
        }
    }

    public static function getCiklikPaidOrderStates($id_lang)
    {
        return Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS('
            SELECT *
            FROM ' . _DB_PREFIX_ . 'order_state os
            LEFT JOIN ' . _DB_PREFIX_ . 'order_state_lang osl ON (os.id_order_state = osl.id_order_state AND osl.id_lang = ' . (int) $id_lang . ')'
            . 'WHERE deleted = 0
                    AND paid = 1
                    AND invoice = 1
            ORDER BY name ASC'
        );
    }

    public static function getCiklikAttributes($attribute_group_id)
    {
        $query = new DbQuery();
        $query->select('a.id_attribute, al.name');
        $query->from('attribute', 'a');
        $query->leftJoin('attribute_lang', 'al', 'al.id_attribute = a.id_attribute');
        $query->where('a.id_attribute_group = ' . (int) Configuration::get($attribute_group_id));
        $query->where('al.id_lang = ' . (int) Configuration::get('PS_LANG_DEFAULT'));

        return Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($query);
    }

    public function beforeUpdateOptions()
    {
        if (Configuration::get(Ciklik::CONFIG_API_TOKEN) !== Tools::getValue(Ciklik::CONFIG_API_TOKEN)) {
            try {
                $ciklikShopApi = new Shop($this->context->link);

                $shopData = $ciklikShopApi->whoIAm([
                    'headers' => [
                        'Authorization' => 'Bearer ' . Tools::getValue(Ciklik::CONFIG_API_TOKEN),
                    ],
                ]);

                if ($shopData instanceof ShopData) {
                    $webservice = new WebserviceKey((int) Configuration::get(Ciklik::CONFIG_WEBSERVICE_ID));

                    $metadataResponse = $ciklikShopApi->metadata(
                        [
                            'prestashop_endpoint' => Tools::getShopDomainSsl(true),
                            'ciklik_encrypted_prestashop_token' => $webservice->key,
                            'supports_json_fingerprint' => '1',
                            'supports_payment_updates' => '1',
                            'module_version' => Ciklik::VERSION,
                        ],
                        [
                            'headers' => [
                                'Authorization' => 'Bearer ' . Tools::getValue(Ciklik::CONFIG_API_TOKEN),
                            ],
                        ]
                    );

                    // Adresse de boutique différente de celle enregistrée chez Ciklik : refusée, rien n'est enregistré
                    if (Shop::isEndpointLocked($metadataResponse)) {
                        $this->errors[] = $this->l('Your shop address has changed. For security reasons, Ciklik must approve this change: please contact Ciklik support.');

                        return;
                    }

                    $failed = !$metadataResponse['status'];
                } elseif ('' === (string) Tools::getValue(Ciklik::CONFIG_API_TOKEN)) {
                    // Jeton vidé : rien à déclarer
                    return;
                } else {
                    $failed = true;
                }

                // Jeton refusé ou déclaration en échec : message générique, sans détail technique
                if ($failed) {
                    $this->errors[] = $this->l('Connection to Ciklik failed. Check your API token and try again; if the problem persists, contact Ciklik support.');

                    return;
                }

                Configuration::updateGlobalValue(Ciklik::CONFIG_HOST, $shopData->host);
                $this->confirmations[] = $this->l('Connection successful');
            } catch (Exception $e) {
                $this->errors[] = $this->l('Connection to Ciklik failed. Check your API token and try again; if the problem persists, contact Ciklik support.');
            }
        }
    }

    public function getService(string $serviceName)
    {
        if ($this->moduleContainer === null) {
            $this->moduleContainer = new PrestaShop\ModuleLibServiceContainer\DependencyInjection\ServiceContainer(
                $this->module->name,
                $this->module->getLocalPath()
            );
        }

        return $this->moduleContainer->getService($serviceName);
    }
}
