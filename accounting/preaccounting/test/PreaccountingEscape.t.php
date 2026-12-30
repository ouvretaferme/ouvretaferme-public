<?php
namespace preaccounting;

/**
 * Ce que la précomptabilité écrit d'une saisie ou d'une adresse s'échappe.
 *
 * Le type d'import et l'onglet voyagent dans l'adresse de l'écran, et l'étape « Export » et la frise des mois
 * les recopiaient tels quels dans leurs liens : une adresse piégée ouvrait l'attribut et y posait une balise. La description d'une opération de
 * caisse, que tout membre de la structure saisit, s'affichait telle quelle dans la colonne du client de
 * l'écran d'import des ventes. L'aperçu de l'onglet Export pose de même le numéro d'une facture et le libellé d'une
 * cagnotte, qui porte le nom du client, dans le texte d'un lien.
 *
 * Lancement : dev/test package=preaccounting file=PreaccountingEscape
 */
class PreaccountingEscapeTest extends \Test {

	private const PAYLOAD = '"><img src=x onerror=alert(1)>';
	private const ESCAPED = '&quot;&gt;&lt;img src=x onerror=alert(1)&gt;';

	public function testExportStepEscapesImportType(): void {

		$get = $_GET;
		$_GET['importType'] = self::PAYLOAD;

		try {
			$search = new \Search(['from' => '2026-01-01', 'to' => '2026-01-31']);
			$html = new PreaccountingUi()->getCheckSteps(new \financialYear\FinancialYear(), 0, 0, 0, 'product', 'import', '/preaccounting/?structure=0', $search, FALSE);
		} finally {
			$_GET = $get;
		}

		$this->assertFalse(str_contains($html, '<img'), 'le type d\'import sort de l\'attribut et pose une balise');
		$this->assertTrue(str_contains($html, 'tab=export&from=2026-01-01&to=2026-01-31&importType='.self::ESCAPED), 'le type d\'import échappé dans le lien de l\'étape Export');

	}

	// La frise recopie l'onglet dans le lien de chaque mois : elle l'échappe sans compter sur
	// PreaccountingLib::determineTab(), qui n'en rend que de connus.
	public function testTimelineEscapesTab(): void {

		$months = [
			['date' => '2026-01-01', 'from' => '2026-01-01', 'to' => '2026-01-31', 'state' => ResumeLib::MONTH_TODO, 'todo' => 2],
			['date' => '2026-02-01', 'from' => '2026-02-01', 'to' => '2026-02-28', 'state' => ResumeLib::MONTH_DONE, 'todo' => 0],
		];

		$search = new \Search(['from' => '2026-01-01', 'to' => '2026-01-31']);

		$html = new PreaccountingUi()->getTimeline($months, new \financialYear\FinancialYear(), $search, self::PAYLOAD, '/preaccounting/?structure=0');

		$this->assertFalse(str_contains($html, '<img'), 'l\'onglet sort de l\'attribut et pose une balise');
		$this->assertTrue(str_contains($html, '&tab='.self::ESCAPED.'&from=2026-02-01&to=2026-02-28'), 'l\'onglet échappé dans le lien d\'un mois');

	}

	public function testExportPreviewEscapesTheDocumentLinks(): void {

		$number = 'F&#1'.self::PAYLOAD;

		$getOperation = fn(string $origin, string $document) => array_replace(array_fill(0, 27, ''), [
			FecLib::FEC_COLUMN_ACCOUNT_LABEL => '70700000',
			FecLib::FEC_COLUMN_DOCUMENT => $document,
			FecLib::FEC_COLUMN_DESCRIPTION => 'Versement - '.self::PAYLOAD,
			FecLib::EXTRA_FEC_COLUMN_ORIGIN => $origin,
		]);

		$html = new PreaccountingUi()->list(
			new \structure\Structure(['id' => PHP_INT_MAX]),
			[$getOperation('invoice', $number), $getOperation('wallet', '12')],
			new \Collection([$number => new \selling\Invoice(['id' => 1])]),
			new \Collection([new \payment\Wallet(['id' => 12, 'customer' => new \selling\Customer(['id' => 3])])])
		);

		$this->assertFalse(str_contains($html, '<img'), 'aucune des deux valeurs ne pose de balise, lu : '.$html);
		$this->assertTrue(str_contains($html, '?name='.urlencode($number).'">'), 'le numéro de facture entier est dans l\'adresse du lien');
		$this->assertTrue(str_contains($html, '>F&amp;#1'.self::ESCAPED.'</a>'), 'le numéro échappé est le texte du lien');
		$this->assertTrue(str_contains($html, '>Versement - '.self::ESCAPED.'</a>'), 'le libellé de la cagnotte échappé est le texte du sien');

	}

	public function testCashDescriptionIsEscaped(): void {

		$eCash = new \cash\Cash([
			'id' => 1,
			'register' => new \cash\Register(['id' => 1]),
			'source' => \cash\Cash::SELL_SALE,
			'type' => \cash\Cash::CREDIT,
			'date' => '2026-01-15',
			'position' => 1,
			'description' => '<script>alert(1)</script>Marché & co',
			'amountIncludingVat' => 12.0,
		]);

		// Le lien vers le cahier se compose sur la structure ouverte, qu'un test d'affichage n'a pas.
		$eStructure = \structure\Structure::hasConnected() ? \structure\Structure::getConnected() : NULL;
		\structure\Structure::setConnected(new \structure\Structure(['id' => PHP_INT_MAX]));

		try {
			[, , , $customer] = new SaleUi()->computeReferenceAmountDateCustomer($eCash, 1.0, FALSE, FALSE);
		} finally {
			if($eStructure === NULL) {
				\structure\Structure::resetConnected();
			} else {
				\structure\Structure::setConnected($eStructure);
			}
		}

		$this->assertFalse(str_contains($customer, '<script>'), 'balise de la description écrite telle quelle');
		$this->assertEquals('&lt;script&gt;alert(1)&lt;/script&gt;Marché &amp; co', $customer, 'la description échappée est la colonne du client');

	}

}
?>
