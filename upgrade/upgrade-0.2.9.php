<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 0.2.9: losowa część w nazwach zapisanych PDF-ów oświadczeń.
 *
 * Nowe pliki dostają ją przy tworzeniu (PdfGenerator::build). Tu zmieniamy
 * nazwy plików sprzed tej wersji, `withdrawal-ODST-2026-000001.pdf` i dalej po
 * kolei: to one dają się pobrać, podstawiając numery, gdy serwer nie blokuje
 * `var/` (OpenLiteSpeed pomija `Deny` z `.htaccess`).
 *
 * Tylko rdzeń, bez klas modułu: w trakcie aktualizacji działają jeszcze stare.
 * Plik, którego nie ma na dysku, zostaje w bazie bez zmian. Plik z losową
 * częścią w nazwie pomijamy, więc ponowne uruchomienie niczego nie psuje.
 *
 * @param Module $module
 */
function upgrade_module_0_2_9($module): bool
{
    $db = Db::getInstance();
    $katalog = _PS_ROOT_DIR_ . '/var/quince_withdrawal/';
    $wiersze = $db->executeS(
        'SELECT `id_withdrawal`, `pdf_filename` FROM `' . _DB_PREFIX_ . 'quince_withdrawal`
         WHERE `pdf_filename` IS NOT NULL AND `pdf_filename` <> ""'
    ) ?: [];

    foreach ($wiersze as $wiersz) {
        $stara = basename((string) $wiersz['pdf_filename']);

        if (preg_match('/-[0-9a-f]{32}\.pdf$/', $stara) || !is_file($katalog . $stara)) {
            continue;
        }

        $nowa = preg_replace('/\.pdf$/i', '', $stara) . '-' . bin2hex(random_bytes(16)) . '.pdf';

        if (!@rename($katalog . $stara, $katalog . $nowa)) {
            PrestaShopLogger::addLog('Quince Withdrawal 0.2.9: could not rename ' . $stara, 2);

            continue;
        }

        $db->update(
            'quince_withdrawal',
            ['pdf_filename' => pSQL($nowa)],
            '`id_withdrawal` = ' . (int) $wiersz['id_withdrawal']
        );
    }

    // Pliki bez wiersza w bazie (np. po usuniętym oświadczeniu) też mają dane
    // klienta i przewidywalną nazwę. Nie kasujemy ich, tylko zmieniamy nazwę.
    foreach (glob($katalog . 'withdrawal-*.pdf') ?: [] as $plik) {
        $stara = basename($plik);

        if (preg_match('/-[0-9a-f]{32}\.pdf$/', $stara)) {
            continue;
        }

        $nowa = preg_replace('/\.pdf$/i', '', $stara) . '-' . bin2hex(random_bytes(16)) . '.pdf';

        if (!@rename($plik, $katalog . $nowa)) {
            PrestaShopLogger::addLog('Quince Withdrawal 0.2.9: could not rename ' . $stara, 2);
        }
    }

    return true;
}
