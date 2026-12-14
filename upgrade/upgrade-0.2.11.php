<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

declare(strict_types=1);

use PrestaShop\PrestaShop\Adapter\EntityTranslation\EntityTranslatorFactory;
use PrestaShop\PrestaShop\Adapter\SymfonyContainer;
use Symfony\Contracts\Translation\TranslatorInterface;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 0.2.11: nazwa zakładki modułu w każdym języku sklepu.
 *
 * Zakładka miała `wording`, ale w tłumaczeniach modułu brakowało tego napisu,
 * więc w menu stało „Withdrawal” w każdym języku. Skrypt od nowa tłumaczy nazwy
 * zakładek we wszystkich językach (TabTranslator, jak przy instalacji języka).
 *
 * Tylko rdzeń PrestaShopa: w trakcie aktualizacji działają jeszcze klasy
 * poprzedniej wersji modułu.
 */
function upgrade_module_0_2_11(Module $module): bool
{
    $container = SymfonyContainer::getInstance();

    if ($container !== null) {
        $translator = $container->get(TranslatorInterface::class);
        $loader = $container->get('prestashop.translation.translator_language_loader');
        $loader->setIsAdminContext(true);

        foreach (Language::getLanguages(false) as $language) {
            try {
                $loader->loadLanguage($translator, $language['locale'], true, null);
                (new EntityTranslatorFactory($translator))->buildFromTableName('tab', $language['locale'])
                    ->translate((int) $language['id_lang'], (int) Context::getContext()->shop->id);
            } catch (Throwable $e) {
                // Nieudane odświeżenie nie może zatrzymać aktualizacji; nazwy zostają, jakie były.
            }
        }
    }

    return true;
}
