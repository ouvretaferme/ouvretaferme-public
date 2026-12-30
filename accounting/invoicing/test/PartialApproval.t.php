<?php
namespace invoicing;

/**
 * Les montants d'une approbation partielle (fr:206), `EventLib::buildPartialApprovalReportedData()` : à chaque taux,
 * approuvé et refusé font ensemble le TTC que la facture déclare (BT-116 + BT-117), et une remise ou des frais de
 * l'en-tête (BG-20, BG-21) se partagent selon le HT de chaque côté. La norme ne dit rien de l'un ni de l'autre, ce sont
 * des choix du produit (décidés les 2026-12-22 et 2026-12-26).
 *
 * Les montants que le panneau montre avant l'envoi (`getPartialApprovalAmounts()`) se comparent ici à ceux que l'envoi
 * déclare. Les deux pages se jouent dans `PartialApprovalPageTest`.
 *
 * Le calcul se joue seul, sans base, sur des factures dont les arrondis séparent ce que la facture déclare de ce que ses
 * lignes font. La même méthode se joue sur une facture relue de la base dans `preaccounting\InvoicingGroupLineTest`, avec
 * les lignes de groupe. L'envoi à la plateforme n'est pas joué : il écrirait un statut réel.
 *
 * Lancement : dev/test package=invoicing file=PartialApproval
 */
class PartialApprovalTest extends \Test {

	private const APPROVED = InvoicingSetting::AMOUNT_APPROVED_INCLUDING_VAT;
	private const REFUSED = InvoicingSetting::AMOUNT_NOT_APPROVED_INCLUDING_VAT;

	public function init(): void {

		// L'adresse que le panneau rappelle porte l'identifiant de la structure, et rien n'est lu en base
		\structure\Structure::setConnected(new \structure\Structure(['id' => PHP_INT_MAX]));

	}

	/**
	 * Un vendeur déclare 3,46 € de TVA sur 63,00 € à 5,5 %, là où le calcul fait 3,47. Le taux approuvé ou refusé en
	 * entier prend son TTC, sans un centime de l'autre côté.
	 */
	public function testWholeRateTakesTheDeclaredAmount(): void {

		$eInvoicing = $this->getInvoicing([[21.00, 5.5], [21.00, 5.5], [21.00, 5.5]], [[5.5, 63.00, 3.46]]);

		$this->assertEquals([[self::APPROVED, 5.5, 66.46]], $this->getReportedAmounts($eInvoicing, [1, 2, 3]), 'tout approuvé');
		$this->assertEquals([[self::REFUSED, 5.5, 66.46]], $this->getReportedAmounts($eInvoicing, []), 'tout refusé');

	}

	/** À un taux partagé, l'approuvé se calcule et le refusé est ce qui reste du TTC déclaré. */
	public function testSharedRateSumsToTheDeclaredAmount(): void {

		// 21,00 + 1,16 = 22,16 de chaque côté ferait 44,32
		$eInvoicing = $this->getInvoicing([[21.00, 5.5], [21.00, 5.5]], [[5.5, 42.00, 2.31]]);
		$this->assertEquals([[self::APPROVED, 5.5, 22.16], [self::REFUSED, 5.5, 22.15]], $this->getReportedAmounts($eInvoicing, [1]), '44,31 en tout');

		// 42,00 + 2,31 = 44,31 approuvés, et 66,46 - 44,31
		$eInvoicing = $this->getInvoicing([[21.00, 5.5], [21.00, 5.5], [21.00, 5.5]], [[5.5, 63.00, 3.46]]);
		$this->assertEquals([[self::APPROVED, 5.5, 44.31], [self::REFUSED, 5.5, 22.15]], $this->getReportedAmounts($eInvoicing, [1, 2]), '66,46 en tout');

		// Le vendeur a arrondi ses lignes : trois fois 6,98 pour une base de 20,95. 13,96 + 2,79 = 16,75, et 25,14 - 16,75
		$eInvoicing = $this->getInvoicing([[6.98, 20.0], [6.98, 20.0], [6.98, 20.0]], [[20.0, 20.95, 4.19]]);
		$this->assertEquals([[self::APPROVED, 20.0, 16.75], [self::REFUSED, 20.0, 8.39]], $this->getReportedAmounts($eInvoicing, [1, 2]), '25,14 en tout');

	}

	/**
	 * Une ligne à 0 € refusée ne refuse aucun montant : l'approuvé est le TTC déclaré, et non 66,47 avec un refusé de
	 * -0,01. La remise de l'en-tête reste alors à l'approuvé.
	 */
	public function testRefusedLineWithoutAmountRefusesNothing(): void {

		$eInvoicing = $this->getInvoicing([[63.00, 5.5], [0.00, 5.5]], [[5.5, 63.00, 3.46]]);

		$this->assertEquals([[self::APPROVED, 5.5, 66.46], [self::REFUSED, 5.5, 0.0]], $this->getReportedAmounts($eInvoicing, [1]), 'la ligne à 0 € refusée');
		$this->assertEquals([[self::REFUSED, 5.5, 66.46], [self::APPROVED, 5.5, 0.0]], $this->getReportedAmounts($eInvoicing, [2]), 'la ligne à 0 € seule approuvée');

		$eInvoicing = $this->getInvoicing([[100.00, 20.0], [0.00, 20.0]], [[20.0, 90.00, 18.00]], allowances: [10.00]);

		$this->assertEquals([[self::APPROVED, 20.0, 108.00], [self::REFUSED, 20.0, 0.0]], $this->getReportedAmounts($eInvoicing, [1]), 'avec une remise de 10,00');

	}

	/** Un taux dont la seule ligne est à 0 € prend aussi son TTC déclaré, ici 12,00 de frais d'en-tête, sans rien de refusé. */
	public function testRateWithOnlyALineWithoutAmount(): void {

		$eInvoicing = $this->getInvoicing([[42.00, 5.5], [0.00, 20.0]], [[5.5, 42.00, 2.31], [20.0, 10.00, 2.00]], charges: [10.00]);

		$this->assertEquals([[self::APPROVED, 5.5, 44.31], [self::APPROVED, 20.0, 12.00]], $this->getReportedAmounts($eInvoicing, [1, 2]), 'tout approuvé');

	}

	/** L'arrondi admis est d'un demi-centime par ligne : un centime sur deux lignes et deux sur quatre, pas deux sur deux. */
	public function testRoundingOfTheLinesIsBounded(): void {

		$lines = [[10.00, 20.0], [10.00, 20.0]];

		$this->assertEquals(
			[[self::APPROVED, 20.0, 12.00], [self::REFUSED, 20.0, 12.01]],
			$this->getReportedAmounts($this->getInvoicing($lines, [[20.0, 20.01, 4.00]]), [1]),
			'un centime, le refusé est la différence avec 24,01'
		);

		$this->assertEquals(
			[[self::APPROVED, 20.0, 12.00], [self::REFUSED, 20.0, 12.00]],
			$this->getReportedAmounts($this->getInvoicing($lines, [[20.0, 20.02, 4.00]]), [1]),
			'deux centimes, chaque côté se calcule sur ses lignes'
		);

		$this->assertEquals(
			[[self::APPROVED, 20.0, 12.00], [self::REFUSED, 20.0, 36.02]],
			$this->getReportedAmounts($this->getInvoicing([...$lines, ...$lines], [[20.0, 40.02, 8.00]]), [1]),
			'deux centimes sur quatre lignes, le refusé est la différence avec 48,02'
		);

	}

	/**
	 * Une remise ou des frais de l'en-tête entrent dans la base du taux, et chaque côté en a sa part : 60,00 € approuvés et
	 * 40,00 € refusés prennent 6,00 et 4,00 d'une remise de 10,00, 9,00 et 6,00 de 15,00 de port. Le côté qui a tout le taux
	 * prend toute la remise.
	 */
	public function testHeaderAllowanceOrChargeIsShared(): void {

		$cases = [
			'remise' => [[[20.0, 90.00, 18.00]], ['allowances' => [10.00]], 108.00, 64.80, 43.20],
			'port' => [[[20.0, 115.00, 23.00]], ['charges' => [15.00]], 138.00, 82.80, 55.20],
			'remise et port' => [[[20.0, 105.00, 21.00]], ['allowances' => [10.00], 'charges' => [15.00]], 126.00, 75.60, 50.40],
			'remise et port qui s\'annulent' => [[[20.0, 100.00, 20.00]], ['allowances' => [10.00], 'charges' => [10.00]], 120.00, 72.00, 48.00],
		];

		foreach($cases as $label => [$vatByRate, $adjustments, $total, $approved, $refused]) {

			$eInvoicing = $this->getInvoicing([[60.00, 20.0], [40.00, 20.0]], $vatByRate, ...$adjustments);

			$this->assertEquals([[self::APPROVED, 20.0, $total]], $this->getReportedAmounts($eInvoicing, [1, 2]), $label.' : tout approuvé');
			$this->assertEquals([[self::REFUSED, 20.0, $total]], $this->getReportedAmounts($eInvoicing, []), $label.' : tout refusé');
			$this->assertEquals([[self::APPROVED, 20.0, $approved], [self::REFUSED, 20.0, $refused]], $this->getReportedAmounts($eInvoicing, [1]), $label.' : taux partagé');

		}

	}

	/**
	 * Une remise se reconnaît à ce que la facture en dit, pas à l'écart qu'elle laisse : 0,40 € sur cent lignes de 1,00 € tient
	 * dans l'arrondi des lignes. 90,00 - 0,36 = 89,64, soit 107,57 TTC, et 119,52 - 107,57.
	 */
	public function testSmallAllowanceIsNotARounding(): void {

		$eInvoicing = $this->getInvoicing(array_fill(0, 100, [1.00, 20.0]), [[20.0, 99.60, 19.92]], allowances: [0.40]);

		$this->assertEquals([[self::APPROVED, 20.0, 107.57], [self::REFUSED, 20.0, 11.95]], $this->getReportedAmounts($eInvoicing, range(1, 90)), 'dix lignes refusées');

	}

	/**
	 * Des lignes de signes opposés se partagent la remise selon leur valeur absolue : 2,63 et 2,37 de 5,00 pour 100,00 et
	 * -90,00, là où leur somme de 10,00 en ferait 50,00 et -45,00.
	 */
	public function testAllowanceOnLinesOfOppositeSigns(): void {

		$eInvoicing = $this->getInvoicing([[100.00, 20.0], [-90.00, 20.0]], [[20.0, 5.00, 1.00]], allowances: [5.00]);

		$this->assertEquals([[self::APPROVED, 20.0, 116.84], [self::REFUSED, 20.0, -110.84]], $this->getReportedAmounts($eInvoicing, [1]), 'la ligne négative refusée');
		$this->assertEquals([[self::APPROVED, 20.0, 6.00]], $this->getReportedAmounts($eInvoicing, [1, 2]), 'les deux approuvées');

	}

	/** Un écart sans remise ni frais n'a rien à partager, une ligne manque : 150,00 déclarés pour 100,00 de lignes. */
	public function testGapWithoutAllowanceNorChargeIsNotShared(): void {

		$eInvoicing = $this->getInvoicing([[60.00, 20.0], [40.00, 20.0]], [[20.0, 150.00, 30.00]]);

		$this->assertEquals([[self::APPROVED, 20.0, 72.00], [self::REFUSED, 20.0, 48.00]], $this->getReportedAmounts($eInvoicing, [1]), 'taux partagé, chaque côté sur ses lignes');
		$this->assertEquals([[self::APPROVED, 20.0, 180.00]], $this->getReportedAmounts($eInvoicing, [1, 2]), 'tout approuvé, le TTC déclaré');

		// Le même écart à un taux qu'aucune ligne ne porte
		$eInvoicing = $this->getInvoicing([[60.00, 20.0]], [[20.0, 60.00, 12.00], [5.5, 10.00, 0.55]]);

		$this->assertEquals([[self::APPROVED, 20.0, 72.00]], $this->getReportedAmounts($eInvoicing, [1]), 'un taux sans ligne, sans frais qui l\'expliquent, n\'est pas déclaré');

	}

	/**
	 * Des frais seuls à leur taux se partagent selon le HT de toutes les lignes : 10,00 à 20 % pour 60,00 et 40,00 de lignes
	 * à 5,5 %, soit 7,20 et 4,80 TTC. Le taux des lignes n'en change pas, 63,30 et 42,20.
	 */
	public function testChargeOnARateWithoutLineIsSharedOnAllLines(): void {

		$eInvoicing = $this->getInvoicing([[60.00, 5.5], [40.00, 5.5]], [[5.5, 100.00, 5.50], [20.0, 10.00, 2.00]], charges: [10.00]);

		$this->assertEquals([[self::APPROVED, 5.5, 105.50], [self::APPROVED, 20.0, 12.00]], $this->getReportedAmounts($eInvoicing, [1, 2]), 'tout approuvé');
		$this->assertEquals([[self::REFUSED, 5.5, 105.50], [self::REFUSED, 20.0, 12.00]], $this->getReportedAmounts($eInvoicing, []), 'tout refusé');
		$this->assertEquals(
			[[self::APPROVED, 5.5, 63.30], [self::REFUSED, 5.5, 42.20], [self::APPROVED, 20.0, 7.20], [self::REFUSED, 20.0, 4.80]],
			$this->getReportedAmounts($eInvoicing, [1]),
			'une ligne refusée'
		);

	}

	/**
	 * Des lignes qui s'annulent : partagées, elles pèsent autant l'une que l'autre, et d'un seul côté ce côté prend tout.
	 * Des lignes toutes à 0 € des deux côtés ne disent pas à qui vont les frais, qui ne sont alors déclarés nulle part.
	 */
	public function testChargeWhenTheLinesMakeZero(): void {

		$eInvoicing = $this->getInvoicing([[10.00, 20.0], [-10.00, 20.0]], [[20.0, 10.00, 2.00]], charges: [10.00]);

		$this->assertEquals([[self::APPROVED, 20.0, 18.00], [self::REFUSED, 20.0, -6.00]], $this->getReportedAmounts($eInvoicing, [1]), 'la ligne négative refusée');
		$this->assertEquals([[self::APPROVED, 20.0, 12.00]], $this->getReportedAmounts($eInvoicing, [1, 2]), 'tout approuvé');
		$this->assertEquals([[self::REFUSED, 20.0, 12.00]], $this->getReportedAmounts($eInvoicing, []), 'tout refusé');

		// Deux lignes s'annulent du côté approuvé, à côté d'une ligne refusée à un autre taux : elle seule pèse
		$eInvoicing = $this->getInvoicing([[10.00, 5.5], [-10.00, 5.5], [30.00, 10.0]], [[5.5, 0.00, 0.00], [10.0, 30.00, 3.00], [20.0, 10.00, 2.00]], charges: [10.00]);

		$this->assertEquals(
			[[self::APPROVED, 5.5, 0.0], [self::REFUSED, 10.0, 33.00], [self::REFUSED, 20.0, 12.00]],
			$this->getReportedAmounts($eInvoicing, [1, 2]),
			'les frais vont au côté qui a un montant'
		);

		$eInvoicing = $this->getInvoicing([[0.00, 20.0], [0.00, 20.0]], [[20.0, 10.00, 2.00]], charges: [10.00]);

		$this->assertEquals([[self::APPROVED, 20.0, 0.0], [self::REFUSED, 20.0, 0.0]], $this->getReportedAmounts($eInvoicing, [1]), 'des lignes à 0 € des deux côtés');
		$this->assertEquals([[self::APPROVED, 20.0, 12.00]], $this->getReportedAmounts($eInvoicing, [1, 2]), 'des lignes à 0 € toutes approuvées');

	}

	/** Deux taux, chacun avec sa part de la remise : 100,00 à 5,5 % et 50,00 à 20 %, 10 % de remise sur chacun. */
	public function testAllowanceOnTwoRates(): void {

		$eInvoicing = $this->getInvoicing(
			[[60.00, 5.5], [40.00, 5.5], [30.00, 20.0], [20.00, 20.0]],
			[[5.5, 90.00, 4.95], [20.0, 45.00, 9.00]],
			allowances: [10.00, 5.00]
		);

		// 54,00 et 36,00 à 5,5 %, puis 27,00 et 18,00 à 20 %
		$this->assertEquals(
			[[self::APPROVED, 5.5, 56.97], [self::REFUSED, 5.5, 37.98], [self::APPROVED, 20.0, 32.40], [self::REFUSED, 20.0, 21.60]],
			$this->getReportedAmounts($eInvoicing, [1, 3]),
			'une ligne refusée à chaque taux'
		);

		$this->assertShown($eInvoicing, [1, 3], [90.00, -9.00, 8.37, 89.37], [60.00, -6.00, 5.58, 59.58], [150.00, -15.00, 13.95, 148.95], 'une ligne refusée à chaque taux');

	}

	/** Le panneau montre les montants que l'envoi déclare, et leur calcul : articles, part de la remise, TVA et total. */
	public function testPanelShowsWhatIsSent(): void {

		$eInvoicing = $this->getInvoicing([[60.00, 20.0], [40.00, 20.0]], [[20.0, 90.00, 18.00]], allowances: [10.00]);
		$invoice = [100.00, -10.00, 18.00, 108.00];

		$this->assertShown($eInvoicing, [1], [60.00, -6.00, 10.80, 64.80], [40.00, -4.00, 7.20, 43.20], $invoice, 'une ligne refusée');
		$this->assertShown($eInvoicing, [1, 2], $invoice, [0.0, 0.0, 0.0, 0.0], $invoice, 'tout approuvé');
		$this->assertShown($eInvoicing, [], [0.0, 0.0, 0.0, 0.0], $invoice, $invoice, 'tout refusé');

		$eInvoicing = $this->getInvoicing([[60.00, 5.5], [40.00, 5.5]], [[5.5, 100.00, 5.50], [20.0, 10.00, 2.00]], charges: [10.00]);

		$this->assertShown($eInvoicing, [1], [60.00, 6.00, 4.50, 70.50], [40.00, 4.00, 3.00, 47.00], [100.00, 10.00, 7.50, 117.50], 'des frais à un taux sans ligne');

		// Sans remise ni frais, le centime que le vendeur a arrondi reste dans les articles
		$eInvoicing = $this->getInvoicing([[6.98, 20.0], [6.98, 20.0], [6.98, 20.0]], [[20.0, 20.95, 4.19]]);

		$this->assertShown($eInvoicing, [1, 2], [13.96, 0.0, 2.79, 16.75], [6.99, 0.0, 1.40, 8.39], [20.95, 0.0, 4.19, 25.14], 'des lignes arrondies');

		// La colonne de la facture se lit sur la facture : une ligne manquante se voit
		$eInvoicing = $this->getInvoicing([[60.00, 20.0], [40.00, 20.0]], [[20.0, 150.00, 30.00]]);

		$this->assertShown($eInvoicing, [1], [60.00, 0.0, 12.00, 72.00], [40.00, 0.0, 8.00, 48.00], [150.00, 0.0, 30.00, 180.00], 'une ligne manquante');

	}

	/**
	 * Une ligne du panneau par montant qui compte : la TVA seulement quand la facture en a, la remise et les frais seulement
	 * quand ils changent le total, et le total seul quand il dit déjà tout.
	 */
	public function testPanelRows(): void {

		$lines = [[60.00, 20.0], [40.00, 20.0]];

		$this->assertEquals(
			[
				['Articles HT', '60,00 €', '40,00 €', '100,00 €'],
				['Remise HT', '-6,00 €', '-4,00 €', '-10,00 €'],
				['TVA', '10,80 €', '7,20 €', '18,00 €'],
				['Montant total TTC', '64,80 €', '43,20 €', '108,00 €'],
			],
			$this->getRows($this->getInvoicing($lines, [[20.0, 90.00, 18.00]], allowances: [10.00]), [1]),
			'une remise'
		);

		$this->assertEquals(
			[
				['Articles HT', '60,00 €', '40,00 €', '100,00 €'],
				['TVA', '12,00 €', '8,00 €', '20,00 €'],
				['Montant total TTC', '72,00 €', '48,00 €', '120,00 €'],
			],
			$this->getRows($this->getInvoicing($lines, [[20.0, 100.00, 20.00]]), [1]),
			'sans remise ni frais'
		);

		$this->assertEquals(
			['Articles HT', 'TVA', 'Montant total TTC'],
			array_column($this->getRows($this->getInvoicing($lines, [[20.0, 100.00, 20.00]], [10.00], [10.00]), [1]), 0),
			'une remise et des frais qui s\'annulent'
		);

		$lines = [[60.00, 0.0], [40.00, 0.0]];

		$this->assertEquals(
			[
				['Articles', '60,00 €', '40,00 €', '100,00 €'],
				['Remise', '-6,00 €', '-4,00 €', '-10,00 €'],
				['Montant total', '54,00 €', '36,00 €', '90,00 €'],
			],
			$this->getRows($this->getInvoicing($lines, [[0.0, 90.00, 0.00]], allowances: [10.00]), [1]),
			'sans TVA, avec une remise'
		);

		$this->assertEquals(
			[['Montant total', '60,00 €', '40,00 €', '100,00 €']],
			$this->getRows($this->getInvoicing($lines, [[0.0, 100.00, 0.00]]), [1]),
			'sans TVA, sans remise ni frais'
		);

	}

	/** Sans rien d'approuvé, la dernière rangée dit que le fournisseur reçoit quand même une approbation partielle, et non un refus. */
	public function testNothingApprovedIsTold(): void {

		$told = ['Aucun montant n\'est approuvé. Votre fournisseur recevra une approbation partielle, et non un refus de la facture.'];

		$cases = [
			'avec TVA et remise' => $this->getInvoicing([[60.00, 20.0], [40.00, 20.0]], [[20.0, 90.00, 18.00]], allowances: [10.00]),
			'sans TVA' => $this->getInvoicing([[60.00, 0.0], [40.00, 0.0]], [[0.0, 100.00, 0.00]]),
		];

		foreach($cases as $label => $eInvoicing) {

			$rows = $this->getRows($eInvoicing, []);

			$this->assertEquals($told, array_last($rows), $label.', tout refusé : la dernière rangée');

			foreach(['une ligne refusée' => [1], 'tout approuvé' => [1, 2]] as $choice => $approvedLineIds) {

				$rowsApproved = $this->getRows($eInvoicing, $approvedLineIds);

				$this->assertEquals(array_column(array_slice($rows, 0, -1), 0), array_column($rowsApproved, 0), $label.', '.$choice.' : les montants seuls');

			}

		}

	}

	/**
	 * Deux articles approuvés à deux taux, 100,00 à 20 % et -113,74 à 5,5 %, font 120,00 et -120,00 TTC : leur total est nul,
	 * mais les deux montants partent, et le panneau ne dit pas que rien n'est approuvé.
	 */
	public function testApprovedAmountsThatCancelAreNotNothing(): void {

		$eInvoicing = $this->getInvoicing(
			[[100.00, 20.0], [-113.74, 5.5], [50.00, 10.0]],
			[[20.0, 100.00, 20.00], [5.5, -113.74, -6.26], [10.0, 50.00, 5.00]]
		);

		$this->assertEquals(
			[[self::APPROVED, 20.0, 120.00], [self::APPROVED, 5.5, -120.00], [self::REFUSED, 10.0, 55.00]],
			$this->getReportedAmounts($eInvoicing, [1, 2]),
			'les deux montants partent'
		);

		$this->assertEquals(['Montant total TTC', '0,00 €', '55,00 €', '55,00 €'], array_last($this->getRows($eInvoicing, [1, 2])), 'le total est la dernière rangée');

	}

	/** Une remise ou des frais seuls gardent le nom que le fournisseur leur donne, échappé. Plusieurs se lisent ensemble. */
	public function testAdjustmentName(): void {

		$cases = [
			'une remise nommée' => [['remise de <b>fidélité</b>' => 10.00], [], 'Remise de <b>fidélité</b> HT'],
			'des frais nommés' => [[], ['éco-participation' => 10.00], 'Éco-participation HT'],
			'des frais sans nom' => [[], [10.00], 'Frais HT'],
			'deux remises' => [['fidélité' => 5.00, 'quantité' => 5.00], [], 'Remises HT'],
			'deux frais' => [[], ['port' => 5.00, 'emballage' => 5.00], 'Frais HT'],
			'une remise et des frais' => [['fidélité' => 5.00], ['port' => 10.00], 'Remises et frais HT'],
		];

		foreach($cases as $label => [$allowances, $charges, $expected]) {

			$amount = 100.00 - array_sum($allowances) + array_sum($charges);

			$this->assertEquals($expected, $this->getRows($this->getInvoicing([[100.00, 20.0]], [[20.0, $amount, $amount * 0.2]], $allowances, $charges), [1])[1][0], $label);

		}

	}

	/** Une ligne négative refusée se déclare en négatif : 10,33 - 3,32 = 7,01, soit 8,41 TTC, dont 12,40 approuvés. */
	public function testLinesOfOppositeSigns(): void {

		$eInvoicing = $this->getInvoicing([[10.33, 20.0], [-3.32, 20.0]], [[20.0, 7.01, 1.40]]);

		$this->assertEquals([[self::APPROVED, 20.0, 12.40], [self::REFUSED, 20.0, -3.99]], $this->getReportedAmounts($eInvoicing, [1]), 'la ligne négative refusée');
		$this->assertEquals([[self::APPROVED, 20.0, 8.41]], $this->getReportedAmounts($eInvoicing, [1, 2]), 'les deux approuvées');

		$eInvoicing = $this->getInvoicing([[10.00, 20.0], [-10.00, 20.0]], [[20.0, 0.00, 0.00]]);

		$this->assertEquals([[self::APPROVED, 20.0, 12.00], [self::REFUSED, 20.0, -12.00]], $this->getReportedAmounts($eInvoicing, [1]), 'des lignes qui s\'annulent');

	}

	/** Sans ventilation, ou à un taux qu'elle ne porte pas, chaque côté se calcule sur ses lignes. */
	public function testRateWithoutBreakdownIsComputedFromTheLines(): void {

		$lines = [[21.00, 5.5], [21.00, 5.5], [21.00, 5.5]];

		foreach(['sans ventilation' => NULL, 'taux absent de la ventilation' => [[20.0, 63.00, 12.60]]] as $label => $vatByRate) {

			$eInvoicing = $this->getInvoicing($lines, $vatByRate);

			$this->assertEquals([[self::APPROVED, 5.5, 66.47]], $this->getReportedAmounts($eInvoicing, [1, 2, 3]), $label.' : tout approuvé');
			$this->assertEquals([[self::APPROVED, 5.5, 44.31], [self::REFUSED, 5.5, 22.16]], $this->getReportedAmounts($eInvoicing, [1, 2]), $label.' : taux partagé');

		}

	}

	/** Un même taux peut figurer plusieurs fois dans la ventilation, sous deux catégories de TVA par exemple : ses entrées s'additionnent. */
	public function testEntriesOfTheSameRateAddUp(): void {

		$eInvoicing = $this->getInvoicing([[10.00, 0.0], [20.00, 0.0]], [[0.0, 10.00, 0.00], [0.0, 20.00, 0.00]]);

		$this->assertEquals([[self::APPROVED, 0.0, 30.00]], $this->getReportedAmounts($eInvoicing, [1, 2]), 'tout approuvé');
		$this->assertEquals([[self::APPROVED, 0.0, 10.00], [self::REFUSED, 0.0, 20.00]], $this->getReportedAmounts($eInvoicing, [1]), 'taux partagé');

		// Les deux bases font 42,00, la somme des lignes : le refusé est la différence avec 44,31, et non 22,16 calculés
		$eInvoicing = $this->getInvoicing([[21.00, 5.5], [21.00, 5.5]], [[5.5, 21.00, 1.15], [5.5, 21.00, 1.16]]);

		$this->assertEquals([[self::APPROVED, 5.5, 22.16], [self::REFUSED, 5.5, 22.15]], $this->getReportedAmounts($eInvoicing, [1]), 'taux partagé, les bases s\'additionnent');

	}

	/**
	 * Ce que le panneau montre de chaque côté et de la facture, en `[articles, remises et frais, TVA, total]`. Le total de
	 * chaque côté est la somme de ce que l'envoi déclare dans ce sens.
	 */
	private function assertShown(Invoicing $eInvoicing, array $approvedLineIds, array $approved, array $refused, array $invoice, string $label): void {

		$amounts = EventLib::getPartialApprovalAmounts($eInvoicing, $approvedLineIds);

		foreach(['approved' => $approved, 'refused' => $refused, 'invoice' => $invoice] as $column => $expected) {
			$this->assertEquals(array_combine(['items', 'adjustment', 'vat', 'total'], $expected), $amounts[$column], $label.' : '.$column);
		}

		foreach(['approved' => self::APPROVED, 'refused' => self::REFUSED] as $column => $typeCode) {

			$sent = array_filter($this->getReportedAmounts($eInvoicing, $approvedLineIds), fn(array $entry) => $entry[0] === $typeCode);

			$this->assertEquals(round(array_sum(array_column($sent, 2)), 2), $amounts[$column]['total'], $label.' : '.$column.', le montant envoyé');

		}

	}

	/** Les lignes du panneau, le texte de chaque cellule tel qu'il se lit. */
	private function getRows(Invoicing $eInvoicing, array $approvedLineIds): array {

		$html = new EventUi()->getPartialApproval($eInvoicing, EventLib::getPartialApprovalAmounts($eInvoicing, $approvedLineIds));
		$document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);

		$getText = fn(\Dom\Element $cell): string => trim(preg_replace('/[\s\x{a0}\x{202f}]+/u', ' ', $cell->textContent));

		return array_map(
			fn(\Dom\Element $row) => array_map($getText, [...$row->querySelectorAll('td')]),
			[...$document->querySelectorAll('tbody tr')]
		);

	}

	/**
	 * Une facture reçue, ses lignes en `[HT, taux]`, numérotées à partir de un, sa ventilation en `[taux, base, TVA]` et les
	 * montants de ses remises et de ses frais d'en-tête, sous leur nom quand ils en ont un. Ses totaux sont ceux de sa
	 * ventilation.
	 */
	private function getInvoicing(array $lines, ?array $vatByRate, array $allowances = [], array $charges = []): Invoicing {

		$cLine = new \Collection();

		foreach($lines as $position => [$amount, $vatRate]) {
			$cLine[] = new Line([
				'id' => $position + 1,
				'subtype' => NULL,
				'netPriceExcludingVat' => $amount,
				'vatRate' => $vatRate,
			]);
		}

		$priceExcludingVat = round(array_sum(array_column($vatByRate ?? [], 1)), 2);
		$vat = round(array_sum(array_column($vatByRate ?? [], 2)), 2);

		$getAdjustments = fn(array $amounts): ?array => ($amounts === []) ? NULL : array_map(
			fn(int|string $reason, float $amount) => ['amount' => $amount, 'reason' => is_string($reason) ? $reason : NULL],
			array_keys($amounts), $amounts
		);

		return new Invoicing([
			'id' => 1,
			'hasVat' => ($vat !== 0.0),
			'cLine' => $cLine,
			'vatByRate' => ($vatByRate === NULL) ? NULL : array_map(fn(array $entry) => ['vatRate' => $entry[0], 'amount' => $entry[1], 'vat' => $entry[2]], $vatByRate),
			'allowances' => $getAdjustments($allowances),
			'charges' => $getAdjustments($charges),
			'priceExcludingVat' => $priceExcludingVat,
			'vat' => $vat,
			'priceIncludingVat' => round($priceExcludingVat + $vat, 2),
		]);

	}

	/** Les entrées déclarées, en `[sens, taux, montant]`. */
	private function getReportedAmounts(Invoicing $eInvoicing, array $approvedLineIds): array {

		return array_map(
			fn(array $entry) => [$entry['type_code'], $entry['value_percent'], $entry['amount']],
			EventLib::buildPartialApprovalReportedData($eInvoicing, $approvedLineIds)
		);

	}

}
?>
