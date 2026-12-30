<?php
namespace taxReturn;

/**
 * Un numéro de compte repris d'un fichier d'écritures peut porter autre chose que des chiffres : les écrans de la
 * liasse l'affichent en texte, encodé une seule fois, et un lien le rend intact à la page qu'il ouvre.
 *
 * Les tableaux sont posés à la main, aucune requête.
 *
 * Lancement : dev/test package=taxReturn file=AccountEscape
 */
class AccountEscapeTest extends \Test {

	const ACCOUNT = '2154"><svg onload=x>&isole=1';
	const ACCOUNT_AMORTIZATION = '28154"><svg onload=y>';
	const DESCRIPTION = 'Bœufs & Cie';

	private \structure\Structure $eStructure;
	private \financialYear\FinancialYear $eFinancialYear;

	public function setUp(): void {

		parent::setUp();

		$this->eStructure = new \structure\Structure(['id' => 1]);
		$this->eFinancialYear = new \financialYear\FinancialYear(['id' => 1, 'startDate' => '2026-01-01', 'endDate' => '2026-12-31', 'eDepositShown' => new Deposit()]);

	}

	public function testFixedAssets(): void {

		$fixedAssets = FixedAssetLib::computeFixedAssets(
			[self::ACCOUNT => 1000.0],
			[self::ACCOUNT => ['opening' => 1000.0, 'debit' => 0.0, 'credit' => 0.0]],
			TRUE
		);

		$h = new FixedAssetUi()->getFixedAssets($this->eStructure, $this->eFinancialYear, $fixedAssets, [self::ACCOUNT => self::DESCRIPTION]);

		$this->assertEscaped($h, 1, 'cadre D : la ligne');

		$this->assertEquals(1, preg_match('/:detailFixedAsset\?([^"]*)"/', $h, $matches), 'cadre D : le lien vers le détail du compte');

		parse_str(html_entity_decode($matches[1] ?? ''), $parameters);

		$this->assertEquals(['account' => self::ACCOUNT], $parameters, 'le lien rend le numéro intact à la page');

	}

	public function testDetailFixedAsset(): void {

		$row = [
			'cases' => ['gross' => NULL, 'previous' => 0, 'dotation' => 100],
			'reversal' => 0.0,
			'assets' => [],
			'amortizations' => [self::ACCOUNT_AMORTIZATION => ['balance' => 100.0, 'opening' => 0.0, 'dotation' => 100.0, 'reversal' => 0.0]],
		];

		$h = new FixedAssetUi()->getDetailFixedAsset($this->eStructure, $this->eFinancialYear, self::ACCOUNT, $row, 5, [], [self::ACCOUNT => self::DESCRIPTION], new \Collection())->body;

		$this->assertEscaped($h, 2, 'détail d\'un compte : l\'en-tête et la ligne sans fiche');
		$this->assertEscaped($h, 1, 'détail d\'un compte : le compte d\'amortissement', self::ACCOUNT_AMORTIZATION);

	}

	public function testDisposals(): void {

		$disposal = $this->getDisposal();
		$totals = FixedAssetLib::getDisposalTotals([$disposal]);

		$screens = [
			'cadre E de la 2139' => new FixedAssetUi()->getDisposals($this->eStructure, $this->eFinancialYear, [$disposal], $totals),
			'cadre III de la 2033' => new FixedAsset2033Ui()->getDisposals($this->eStructure, $this->eFinancialYear, FixedAsset2033Lib::computeDisposals([$disposal])),
			'2152' => new Form2143Ui()->getDisposals($this->eStructure, $this->eFinancialYear, FixedAsset2143Lib::computeDisposals([$disposal])),
			'plus-value à long terme' => new LineUi()->getDetail($this->eStructure, $this->eFinancialYear, ResultLib::LONG_GAIN, [$disposal], $totals)->body,
			'amortissements différés' => new LineUi()->getDeferredDetail($this->eStructure, $this->eFinancialYear, ['deferredDisposals' => [['disposal' => $disposal, 'amount' => 100.0]], 'deferred' => 100.0])->body,
		];

		foreach($screens as $name => $h) {
			$this->assertEscaped($h, 1, $name);
			$this->assertTrue(str_contains($h, encode(self::ACCOUNT.' '.self::DESCRIPTION)), $name.' : le libellé suit, encodé une seule fois');
		}

		$this->assertEscaped(new FixedAssetUi()->getDetailDisposal($this->eStructure, $this->eFinancialYear, $disposal, FALSE, FALSE)->body, NULL, 'détail d\'une cession');

	}

	/**
	 * @param ?int $expected Le nombre d'apparitions attendu, NULL quand il suffit que le numéro s'affiche
	 */
	private function assertEscaped(string $h, ?int $expected, string $screen, string $accountLabel = self::ACCOUNT): void {

		$count = substr_count($h, encode($accountLabel));

		$this->assertTrue(($expected === NULL) ? $count > 0 : $count === $expected, $screen.' : le numéro s\'affiche encodé ('.$count.' fois)');
		$this->assertFalse(str_contains($h, '<svg onload='), $screen.' : jamais en HTML');
		$this->assertFalse(str_contains($h, encode(encode($accountLabel))), $screen.' : jamais encodé deux fois');

	}

	private function getDisposal(): array {

		return FixedAssetLib::classify([
			'type' => 'asset',
			'asset' => 1,
			'accountLabel' => self::ACCOUNT,
			'description' => self::DESCRIPTION,
			'date' => '2026-06-01',
			'disposalReason' => \asset\Asset::SALE,
			'price' => 1500.0,
			'gross' => 1000.0,
			'economic' => 500.0,
			'excess' => 100.0,
			'deferred' => 100.0,
			'reputed' => 0.0,
			'fiscalBefore' => 0.0,
			'isReputedDurationMissing' => FALSE,
			'fiscalMode' => \asset\Asset::WITHOUT,
			'reputedFrom' => NULL,
			'reintegrated' => 0.0,
			'excessRemaining' => 0.0,
			'entryDate' => '2020-01-01',
			'isEntryFromMicro' => FALSE,
			'lossDate' => NULL,
			'isIndemnityAfter' => FALSE,
			'lossReintegrated' => 0.0,
			'lossDeducted' => 0.0,
		]);

	}

}
?>
