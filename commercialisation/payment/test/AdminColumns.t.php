<?php
namespace payment;

/**
 * Les colonnes de la liste des paiements de l'administration : la largeur que les autres laissent va aux deux noms, celui de
 * la structure et celui du client.
 *
 * Lancement : dev/test package=payment file=AdminColumns
 */
class AdminColumnsTest extends \Test {

	public function testTheRoomGoesToTheNames(): void {

		$rules = \dev\CssLib::parseRules(file_get_contents(\dev\SentinelLib::getRoot().'/commercialisation/payment/static/css/admin.css'));
		$getSetters = fn(array $properties) => array_values(array_filter($rules, fn(array $rule) => array_intersect(array_column($rule['declarations'], 0), $properties) !== []));
		$setters = $getSetters(['grid-template-columns', 'grid-template', 'grid']);

		$this->assertEquals([[['.payment-admin-payments'], '']], array_map(fn(array $rule) => [$rule['selectors'], $rule['media']], $setters), 'une seule règle de la feuille pose les colonnes, à toutes les largeurs');

		$declarations = array_column($setters[0]['declarations'] ?? [], 1, 0);

		preg_match_all('/var\((--[\w-]+)\)/', $declarations['grid-template-columns'] ?? '', $variables);

		$this->assertEquals($setters, $getSetters($variables[1]), 'et aucune autre ne change une largeur qu\'elle emploie');

		$template = preg_replace_callback('/var\((--[\w-]+)\)/', fn(array $name) => $declarations[$name[1]] ?? '', $declarations['grid-template-columns'] ?? '');
		$template = preg_replace_callback('/repeat\((\d+), ([\w-]+)\)/', fn(array $repeat) => implode(' ', array_fill(0, (int)$repeat[1], $repeat[2])), $template);

		preg_match_all('/[\w-]+(?:\([^)]*\))?/', $template, $tracks);

		$html = new AdminUi()->displayPayments(new \Collection([new Payment([
			'id' => 1,
			'structure' => new \structure\Structure(['id' => 1, 'name' => 'zzColonnes']),
			'customer' => new \selling\Customer(['id' => 1, 'type' => \selling\Customer::PRO, 'name' => 'zzClient']),
			'source' => Payment::WALLET,
			'methodName' => 'Espèces',
			'amountIncludingVat' => 40.0,
			'status' => Payment::PAID,
			'paidAt' => '2026-12-12',
			'createdAt' => '2026-12-11 10:00:00',
		])]), 1, 0, new \Search());

		$columns = [];

		foreach(\Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('.util-table-head > :not(.util-table-stack-card-only)') as $position => $head) {
			$columns[trim($head->firstChild->textContent)] = $tracks[0][$position] ?? NULL;
		}

		$this->assertEquals(count($tracks[0]), count($columns), 'une piste par colonne : '.$template);
		$this->assertEquals([s("Structure"), s("Client")], array_keys(array_filter($columns, fn(?string $track) => str_contains((string)$track, 'fr'))), 'les noms, et eux seuls, prennent le reste');
		$this->assertEquals([s("Structure") => 'minmax(min-content, 3fr)', s("Client") => 'minmax(min-content, 2fr)'], array_intersect_key($columns, [s("Structure") => TRUE, s("Client") => TRUE]), 'et leur mot le plus long tient');
		$this->assertEquals([s("Montant")], array_values(array_diff(array_keys(array_filter($columns, fn(?string $track) => $track === 'auto')), ['#'])), 'seuls le numéro et le montant gardent leur contenu entier');

	}

}
?>
