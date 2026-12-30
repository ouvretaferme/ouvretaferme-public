<?php
namespace town;

/**
 * Ce que la scène du bourg calcule de sa charge, éprouvé sous node sur les classes servies
 * (`static/js/town.js`, `TownTreasury` et `TownFlows`) : le montant du cochon au premier et au dernier
 * instant de chaque mois, le net cumulé des lieux face à la trésorerie, la présence du lieu
 * « Autres », et les tas du quai des achats.
 *
 * Le net des lieux n'égale celui de la trésorerie que sur des pièces équilibrées dont toutes les lignes
 * tombent dans le même mois : le test l'affirme sur un décor qui tient ces deux conditions, puis montre
 * l'écart que laisse chacune quand elle tombe.
 *
 * Ces cas posent leurs écritures dans la base. Ceux qui n'en ont pas besoin sont dans `Scene.t.php`, hors de `AccountingTest`,
 * dont chaque cas attend et tient les verrous de la structure de référence.
 *
 * Lancement : dev/test package=town file=SceneOperations
 */
class SceneOperationsTest extends \account\AccountingTest {

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2026-12-31 18:00:00');

	}

	private function createPiece(string $date, array $lines): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach($lines as [$accountNumber, $type, $amount, $lineDate]) {

			\journal\OperationLib::createFromValues([
				'financialYear' => $this->financialYearByYear('2026')['id'],
				'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD)['id'],
				'hash' => $hash,
				'accountNumber' => $accountNumber,
				'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
				'date' => $lineDate ?? $date,
				'paymentDate' => NULL,
				'description' => 'Test de la scène du bourg',
				'document' => 'Test de la scène du bourg',
				'amount' => $amount,
				'type' => $type,
				'vatRate' => 0,
			]);

		}

	}

	/**
	 * Des pièces équilibrées, chacune dans un seul mois, sur plusieurs lieux, avec un virement interne.
	 */
	private function createBalancedPieces(): void {

		$this->createPiece('2026-01-10', [['512', \journal\Operation::DEBIT, 1200.40, NULL], ['701', \journal\Operation::CREDIT, 1000.40, NULL], ['44571', \journal\Operation::CREDIT, 200.00, NULL]]);
		$this->createPiece('2026-01-20', [['512', \journal\Operation::CREDIT, 350.75, NULL], ['601', \journal\Operation::DEBIT, 350.75, NULL]]);
		$this->createPiece('2026-03-05', [['531', \journal\Operation::DEBIT, 80.00, NULL], ['512', \journal\Operation::CREDIT, 80.00, NULL]]);
		$this->createPiece('2026-03-31', [['512', \journal\Operation::CREDIT, 1500.00, NULL], ['421', \journal\Operation::DEBIT, 1500.00, NULL]]);
		$this->createPiece('2026-07-01', [['512', \journal\Operation::DEBIT, 2500.00, NULL], ['4551', \journal\Operation::CREDIT, 2500.00, NULL]]);
		$this->createPiece('2026-12-31', [['512', \journal\Operation::CREDIT, 99.99, NULL], ['2154', \journal\Operation::DEBIT, 99.99, NULL]]);

	}

	/**
	 * Ce que la scène lit de la charge de l'exercice, mois par mois : le montant du cochon au premier et
	 * au dernier instant, le solde au début et à la fin du mois, et le net cumulé de tous les lieux.
	 */
	private function readScene(): array {

		$payload = TownLib::getPayload($this->eStructure, $this->financialYearByYear('2026'));

		$script = '
			const { readFileSync } = require("node:fs");

			// town.js est un script de page : il ne touche le document que pour s\'abonner au sommeil de la navigation
			const document = { addEventListener() {} };
			const { TownScene, TownTreasury, TownFlows } = new Function("document", readFileSync('.json_encode(LIME_DIRECTORY.'/accounting/town/static/js/town.js').', "utf8") + readFileSync('.json_encode(LIME_DIRECTORY.'/accounting/town/static/js/townVehicles.js').', "utf8") + readFileSync('.json_encode(LIME_DIRECTORY.'/accounting/town/static/js/townCurves.js').', "utf8") + "; return { TownScene, TownTreasury, TownFlows };")(document);

			const payload = '.json_encode($payload).';
			const treasury = new TownTreasury(payload.treasury, TownScene.MONTH, TownScene.COINS_PER_YEAR);
			const flows = new TownFlows(payload.places, treasury);
			const places = Object.keys(payload.places);

			const months = payload.financialYear.months.map((name, month) => {

				// Le dernier instant d\'un mois est celui où la scène s\'arrête quand on le choisit dans la frise
				const first = month * TownScene.MONTH;
				const last = (month + 1) * TownScene.MONTH - TownFlows.STOP;
				return {
					first: treasury.balanceAt(first),
					last: treasury.balanceAt(last),
					start: treasury.start(month),
					end: treasury.balances[month],
					net: places.reduce((total, place) => total + flows.netAt(place, last), 0),
					sheets: places.every(place => {
						const { before, after } = flows.month(place, month).net;
						return Math.abs(before - flows.netAt(place, first)) < .01 && Math.abs(after - flows.netAt(place, last)) < .01;
					}),
					coins: places.reduce((total, place) => total + flows.coins(place)[0][month] + flows.coins(place)[1][month], 0)
				};

			});

			process.stdout.write(JSON.stringify({ opening: treasury.opening, months, other: flows.has("other") }));
		';

		return $this->node($script);

	}

	private function node(string $script): array {

		return \scene\NodeTest::run($this, $script, 'ce test éprouve les calculs de la scène du bourg');

	}

	public function testPigShowsTheSheetAtBothEndsOfEveryMonth(): void {

		$this->createBalancedPieces();

		$scene = $this->readScene();

		$this->assertEquals(12, count($scene['months']), 'un mois de scène par mois de l\'exercice');

		foreach($scene['months'] as $month => $values) {
			$this->assertEquals(round($values['start'], 2), round($values['first'], 2), 'au premier instant du mois '.($month + 1).', le cochon porte « Au début du mois »');
			$this->assertEquals(round($values['end'], 2), round($values['last'], 2), 'au dernier instant du mois '.($month + 1).', le cochon porte « À la fin du mois »');
		}

	}

	public function testPlacesExplainTheTreasuryOnBalancedPieces(): void {

		$this->createBalancedPieces();

		$scene = $this->readScene();

		foreach($scene['months'] as $month => $values) {
			$this->assertEquals(round($values['end'] - $scene['opening'], 2), round($values['net'], 2), 'à la fin du mois '.($month + 1).', le net des lieux est l\'écart de la trésorerie avec le début de l\'exercice');
		}

		$this->assertEquals([TRUE], array_values(array_unique(array_column($scene['months'], 'sheets'))), 'la fiche d\'un lieu donne, avant et après le mois, le montant que son étiquette affiche au début et à la fin du mois');
		$this->assertTrue($scene['months'][0]['coins'] > 0, 'les lieux font rouler des pièces le mois où ils bougent');
		$this->assertEquals(0, $scene['months'][1]['coins'], 'et aucune un mois sans mouvement');

	}

	public function testPieceAcrossTwoMonthsLeavesAGapUntilItsSecondLine(): void {

		// La banque le 31 mars, la contrepartie le 1er avril : les lieux sont en retard de 200 à la fin de mars, à jour en avril
		$this->createPiece('2026-03-31', [['512', \journal\Operation::DEBIT, 200.00, NULL], ['701', \journal\Operation::CREDIT, 200.00, '2026-04-01']]);

		$scene = $this->readScene();

		$this->assertEquals(200.00, round($scene['months'][2]['end'] - $scene['opening'] - $scene['months'][2]['net'], 2), 'l\'écart de mars');
		$this->assertEquals(0.0, round($scene['months'][3]['end'] - $scene['opening'] - $scene['months'][3]['net'], 2), 'résorbé en avril');

	}

	public function testUnbalancedPieceLeavesItsGapToTheEnd(): void {

		$this->createPiece('2026-10-10', [['512', \journal\Operation::DEBIT, 100.00, NULL], ['701', \journal\Operation::CREDIT, 90.00, NULL]]);

		$scene = $this->readScene();

		$this->assertEquals(0.0, round($scene['months'][8]['end'] - $scene['opening'] - $scene['months'][8]['net'], 2), 'aucun écart avant la pièce');
		$this->assertEquals(10.00, round($scene['months'][11]['end'] - $scene['opening'] - $scene['months'][11]['net'], 2), 'l\'écart de la pièce reste jusqu\'à la clôture, aucun lieu ne le reçoit');
		$this->assertEquals(FALSE, $scene['other'], 'et « Autres » ne nait pas d\'un reliquat');

	}

	public function testOtherIsAbsentFromAnExerciseThatNeverUsesIt(): void {

		$this->createBalancedPieces();

		$this->assertEquals(FALSE, $this->readScene()['other'], 'aucun compte sans lieu de tout l\'exercice');

	}

	public function testOtherIsThereAllYearOnceUsed(): void {

		$this->createBalancedPieces();

		// Un virement en attente reçu en septembre : « Autres » existe dès janvier, à zéro, et ne nait pas en cours
		// d'année
		$this->createPiece('2026-09-09', [['512', \journal\Operation::DEBIT, 9000.00, NULL], ['471', \journal\Operation::CREDIT, 9000.00, NULL]]);

		$scene = $this->readScene();

		$this->assertEquals(TRUE, $scene['other'], 'un compte sans lieu dans l\'exercice');
		$this->assertEquals(round($scene['months'][11]['end'] - $scene['opening'], 2), round($scene['months'][11]['net'], 2), 'et son montant entre dans le net des lieux');

	}

	/**
	 * Le quai des achats, lu sur la charge d'un exercice : quelles familles ont un tas et dans quel ordre, ce que dit
	 * l'étiquette de chacune aux deux bouts de chaque mois face à sa fiche, combien d'objets porte son tas, et le chemin des
	 * familles au net du lieu des fournisseurs.
	 */
	public function testQuayFollowsTheSheetOfEveryFamily(): void {

		// Des plants avec leur TVA, puis rendus en avril ; de l'énergie sous l'euro, puis un avoir plus gros qu'elle ; un
		// entretien de trente centimes ; une charge de gestion ; un gros achat sans famille propre
		$this->createPiece('2026-01-10', [['512', \journal\Operation::CREDIT, 120.00, NULL], ['60112', \journal\Operation::DEBIT, 100.00, NULL], ['44566', \journal\Operation::DEBIT, 20.00, NULL]]);
		$this->createPiece('2026-02-10', [['512', \journal\Operation::CREDIT, 0.80, NULL], ['60611', \journal\Operation::DEBIT, 0.80, NULL]]);
		$this->createPiece('2026-03-10', [['512', \journal\Operation::CREDIT, 0.30, NULL], ['6155', \journal\Operation::DEBIT, 0.30, NULL]]);
		$this->createPiece('2026-04-10', [['512', \journal\Operation::DEBIT, 100.00, NULL], ['60112', \journal\Operation::CREDIT, 100.00, NULL]]);
		$this->createPiece('2026-05-10', [['512', \journal\Operation::CREDIT, 15.00, NULL], ['651', \journal\Operation::DEBIT, 15.00, NULL]]);
		$this->createPiece('2026-06-10', [['512', \journal\Operation::CREDIT, 2000.00, NULL], ['601', \journal\Operation::DEBIT, 2000.00, NULL]]);
		$this->createPiece('2026-07-10', [['512', \journal\Operation::DEBIT, 5.00, NULL], ['60611', \journal\Operation::CREDIT, 5.00, NULL]]);

		$payload = TownLib::getPayload($this->eStructure, $this->financialYearByYear('2026'));

		$quay = $this->node('
			const { readFileSync } = require("node:fs");

			const document = { addEventListener() {} };
			const { TownScene, TownTreasury, TownFlows, TownPurchases } = new Function("document", readFileSync('.json_encode(LIME_DIRECTORY.'/accounting/town/static/js/town.js').', "utf8") + readFileSync('.json_encode(LIME_DIRECTORY.'/accounting/town/static/js/townVehicles.js').', "utf8") + readFileSync('.json_encode(LIME_DIRECTORY.'/accounting/town/static/js/townCurves.js').', "utf8") + "; return { TownScene, TownTreasury, TownFlows, TownPurchases };")(document);

			const payload = '.json_encode($payload).';
			const treasury = new TownTreasury(payload.treasury, TownScene.MONTH, TownScene.COINS_PER_YEAR);
			const flows = new TownFlows(payload.places, treasury);
			const purchases = new TownPurchases(payload.places.suppliers, treasury);
			const amount = TownScene.prototype.amount;

			const first = month => month * TownScene.MONTH;
			const last = month => (month + 1) * TownScene.MONTH - TownFlows.STOP;
			const months = payload.financialYear.months.map((name, month) => month);
			const all = Object.keys(purchases.flows.places);

			process.stdout.write(JSON.stringify({
				coin: treasury.coin,
				families: purchases.families,
				labels: all.every(family => months.every(month => {
					const { before, after } = purchases.month(family, month);
					return amount(purchases.paidAt(family, first(month))) === amount(before) && amount(purchases.paidAt(family, last(month))) === amount(after);
				})),
				amounts: Object.fromEntries(all.map(family => [family, months.map(month => amount(purchases.paidAt(family, last(month))))])),
				counts: Object.fromEntries(all.map(family => [family, months.map(month => purchases.countAt(family, last(month)))])),
				capacities: Object.fromEntries(purchases.families.map(family => [family, purchases.getCapacity(family)])),
				settled: months.every(month => {
					const { total, vat, other } = purchases.summary(month);
					return Math.abs(total + vat + other + flows.netAt("suppliers", last(month))) < .005;
				}),
				summary: purchases.summary(6),
				plants: purchases.month("plants", 3)
			}));
		');

		$this->assertEquals(5, $quay['coin'], 'la valeur d\'une pièce de cet exercice, d\'où le nombre d\'objets');
		$this->assertEquals(['plants', 'energy', 'other'], $quay['families'], 'une famille qui n\'atteint jamais l\'euro n\'a pas de tas, les autres se rangent par montant de fin d\'exercice, « Autres achats » en dernier');
		$this->assertTrue($quay['labels'], 'aux deux bouts de chaque mois, l\'étiquette d\'une famille dit les lignes « À la fin du mois précédent » et « À la fin du mois » de sa fiche');

		$this->assertEquals([100, 100, 100, 0, 0, 0, 0, 0, 0, 0, 0, 0], $quay['amounts']['plants'], 'les plants, réglés en janvier et rendus en avril');
		$this->assertEquals([20, 20, 20, 0, 0, 0, 0, 0, 0, 0, 0, 0], $quay['counts']['plants'], 'un objet par valeur de pièce, et plus aucun à 0 €');
		$this->assertEquals([0, 1, 1, 1, 1, 1, -4, -4, -4, -4, -4, -4], $quay['amounts']['energy'], 'l\'énergie, à quatre-vingts centimes puis sous zéro');
		$this->assertEquals([0, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1], $quay['counts']['energy'], 'un objet dès que l\'étiquette dit 1 €, loin d\'une pièce, et un encore sous zéro');
		$this->assertEquals([0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0], $quay['counts']['maintenance'], 'aucun objet à 0 €');
		$this->assertEquals(['plants' => 20, 'energy' => 1, 'other' => 400], $quay['capacities'], 'le plus haut de chaque tas');

		$this->assertTrue($quay['settled'], 'à la fin de chaque mois, les familles, la TVA de ces achats et les autres comptes font le net du lieu, vu de la trésorerie');
		$this->assertEquals([['plants', 0], ['energy', -4.2], ['other', 2000]], $quay['summary']['families'], 'la fiche du quai en juillet, famille par famille');
		$this->assertEquals([1996.1, 20, 15], [round($quay['summary']['total'], 2), $quay['summary']['vat'], $quay['summary']['other']], 'puis le total de toutes les familles, entretien compris, la TVA et la charge de gestion');
		$this->assertEquals(['paid' => 0, 'refunded' => 100, 'before' => 100, 'after' => 0], array_diff_key($quay['plants'], ['accounts' => TRUE]), 'la fiche des plants en avril');
		$this->assertEquals([-100], array_column($quay['plants']['accounts'], 'paid'), 'et son compte, rendu');

	}

}
?>
