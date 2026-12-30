<?php
namespace quotation;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les prix d'une collecte terminée et les aperçus des réglages, lus au téléphone : la tête nomme une fois ce que portent
 * les deux rangées d'une cotation, et chaque rang garde ses valeurs sans redire leur nom. Le bureau garde ses colonnes.
 * Le rendu à 360 px se juge dans Chrome.
 *
 * Les cotations sont écrites à la main, sans base.
 *
 * Lancement : dev/test package=quotation file=PhoneCollect
 */
class PhoneCollectTest extends \Test {

	use \main\PhoneFixture;

	private const int COMMUNITY = 990000301;

	public function testTheTeamReadsEachPriceWithItsRanges(): void {

		$html = $this->getPrices();

		$document = $this->getPhone($html);

		$this->assertEquals([['Produit', 'Fourchette'], ['Prix', 'Sans écrêtage']], $this->getHead($document), 'la tête du téléphone');

		$this->assertEquals([
			['Carotte par kg', '2,88 €', '2,55 € à 3,15 €', '21 producteurs', '2,40 € à 3,35 €'],
			['Poireau par botte', '3,04 €', '—', '6 producteurs', '1,95 € à 4,05 €'],
		], $this->getRows($document, '.is-collect', ['.quotation-table-name', '.quotation-table-price', '.quotation-table-range:not(.quotation-table-untrimmed)', '.quotation-table-structures', '.quotation-table-untrimmed']), 'chaque cotation garde son prix, sa fourchette, ses producteurs et ses extrêmes');

		$this->assertSaidOnce($document);

		$this->assertEquals([['Produit'], ['Prix', 'TTC'], ['Fourchette'], ['Sans écrêtage'], ['Producteurs']], $this->getHead($this->getDesktopDocument($html)), 'les colonnes du bureau');

	}

	public function testAContributorReadsItsGapUnderThePrice(): void {

		$html = $this->getPageMember(TRUE);

		$document = $this->getPhone($html);

		$this->assertEquals([['Produit', 'Fourchette'], ['Prix', 'Votre écart']], $this->getHead($document), 'la tête du téléphone');

		$this->assertEquals([
			['Carotte par kg', '2,88 €', '2,55 € à 3,15 €', '21 producteurs', '▲ 12 %'],
			['Poireau par botte', '3,04 €', '—', '6 producteurs', ''],
		], $this->getRows($document, '.is-collect', ['.quotation-table-name', '.quotation-table-price', '.quotation-table-range', '.quotation-table-structures', '.quotation-table-deviation']), 'l\'écart de sa ferme suit la cotation qu\'elle a donnée, et l\'autre n\'en montre aucun');

		$this->assertEquals(1, $document->querySelectorAll('.is-collect .quotation-position')->length, 'la jauge de sa position reste au téléphone');

		$this->assertSaidOnce($document);

		$this->assertEquals([['Produit'], ['Prix', 'TTC'], ['Fourchette'], ['Producteurs'], ['Votre position'], ['Votre écart']], $this->getHead($this->getDesktopDocument($html)), 'les colonnes du bureau');

	}

	/** La fourchette est la contrepartie des prix donnés : la tête ne la nomme pas à qui ne la lit pas. */
	public function testAMemberWithoutPricesReadsNoRange(): void {

		$document = $this->getPhone($this->getPageMember(FALSE));

		$this->assertEquals([['Produit'], ['Prix']], $this->getHead($document), 'la tête du téléphone');

		$this->assertEquals([
			['Carotte par kg', '2,88 €', '', '21 producteurs', ''],
			['Poireau par botte', '3,04 €', '', '6 producteurs', ''],
		], $this->getRows($document, '.is-collect', ['.quotation-table-name', '.quotation-table-price', '.quotation-table-range', '.quotation-table-structures', '.quotation-table-deviation']), 'le prix et les producteurs, sans la fourchette ni l\'écart');

	}

	public function testTheCommunityPreviewComparesBeforeAndAfter(): void {

		$row = fn(string $name, int $dropped) => [
			'eQuotation' => $this->getQuotation($name, 'kg'),
			'structures' => 12, 'dropped' => $dropped, 'mean' => 10.4, 'before' => 9.96, 'after' => 9.69,
		];

		$document = $this->getPhone(new CommunityUi()->getPreview([$row('Haricot vert', 3), $row('Mâche', 0), $row('Radis', 1)], TRUE, '2026-09-10'));

		$this->assertEquals([['Cotation', 'Fermes, moyenne'], ['Après', 'Avant']], $this->getHead($document), 'la tête du téléphone');

		$this->assertEquals([
			['Haricot vert par kg', '12 fermes', '3 écartées', '10,40 €', '9,96 €', '9,69 € -0,27 €'],
			['Mâche par kg', '12 fermes', '10,40 €', '9,96 €', '9,69 € -0,27 €'],
			['Radis par kg', '12 fermes', '1 écartée', '10,40 €', '9,96 €', '9,69 € -0,27 €'],
		], $this->getCells($document), 'chaque cotation garde ses fermes, ses écartées, sa moyenne et ses deux prix');

		$this->assertSaidOnce($document);

	}

	public function testTheCollectPreviewComparesPublishedAndAfter(): void {

		$document = $this->getPhone(new CollectUi()->getPreview(new Collect(['preview' => [
			'moved' => [['eQuotation' => $this->getQuotation('Myrtille', 'kg'), 'structuresBefore' => 22, 'structuresAfter' => 19, 'before' => 17.97, 'after' => 18.5]],
			'new' => [],
			'removed' => [['eQuotation' => $this->getQuotation('Carotte', 'kg'), 'structuresBefore' => 21, 'structuresAfter' => NULL, 'before' => 2.88, 'after' => NULL]],
		]])));

		$this->assertEquals([['Cotation'], ['Après', 'Publié']], $this->getHead($document), 'la tête du téléphone');

		$this->assertEquals([
			['Myrtille par kg', '22 → 19 fermes', '17,97 €', '18,50 € +0,53 €'],
			['Carotte par kg', '21 fermes → —', '2,88 €', '— Retiré'],
		], $this->getCells($document), 'une cotation qui bouge et une cotation retirée gardent leurs fermes et leurs deux prix');

		$this->assertSaidOnce($document);

	}

	/** L'unité suit le décompte et non la cellule, dont la seconde ligne précise les réponses automatiques. */
	public function testAClosedCollectSaysItsAnswers(): void {

		$collect = fn(int $id, int $total, int $automatic) => new Collect([
			'id' => $id, 'community' => new \structure\Structure(['id' => self::COMMUNITY]), 'name' => 'Automne '.$id,
			'createdAt' => '2026-10-01 09:00:00', 'endsAt' => '2026-10-20', 'closedAt' => '2026-10-20 18:00:00', 'builtAt' => '2026-10-21 05:00:00',
			'departments' => [], 'organic' => FALSE, 'cSection' => new \Collection(), 'cSector' => new \Collection(),
			'answers' => ['answered' => $total, 'total' => $total, 'automatic' => $automatic],
		]);

		$document = $this->getPhone(new CollectUi()->getClosed(new \structure\Structure(['id' => self::COMMUNITY, 'name' => 'zzTest réseau', 'type' => \structure\Structure::COMMUNITY, 'communityType' => \structure\Structure::NETWORK]), new \Collection([$collect(1, 12, 3), $collect(2, 1, 0)])));

		$this->assertEquals(['12 sur 12 réponsesdont 3 automatiquement', '1 sur 1 réponse'], array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('.util-table-row > .quotation-collects-answers'))), 'le décompte et son unité accordée, puis les réponses automatiques');

	}

	/** L'écran du téléphone, où la feuille du design system imprime l'unité à la suite de sa valeur. */
	private function getPhone(string $html): \Dom\HTMLDocument {

		$document = $this->getPhoneDocument($html);

		foreach($document->querySelectorAll('.util-table-unit') as $node) {
			$node->append(' '.$node->getAttribute('data-unit'));
		}

		return $document;

	}

	/** Un nom imprimé devant chaque valeur se redirait à chaque rang : la tête le porte seule. */
	private function assertSaidOnce(\Dom\HTMLDocument $document): void {
		$this->assertEquals(0, $document->querySelectorAll('.util-table-row [data-label]')->length, 'aucun rang ne redit le nom de ses colonnes');
	}

	private function getQuotation(string $name, string $unit, array $properties = []): Quotation {
		return new Quotation(['name' => $name, 'unit' => new \product\Unit(['id' => 1, 'fqn' => $unit, 'singular' => $unit, 'short' => $unit])] + $properties);
	}

	private function getQuotations(): \Collection {

		$eSector = new Sector(['id' => 1, 'name' => 'Légumes']);

		return new \Collection([
			$this->getQuotation('Carotte', 'kg', ['sector' => $eSector, 'deviation' => 0.12, 'resultPrivate' => ['n' => 21, 'price' => 2.88, 'min' => 2.55, 'max' => 3.15, 'lowest' => 2.4, 'highest' => 3.35]]),
			$this->getQuotation('Poireau', 'botte', ['sector' => $eSector, 'deviation' => NULL, 'resultPrivate' => ['n' => 6, 'price' => 3.04, 'min' => 3.04, 'max' => 3.04, 'lowest' => 1.95, 'highest' => 4.05]]),
		]);

	}

	private function getCollect(array $properties): Collect {

		return new Collect($properties + [
			'id' => 1, 'community' => new \structure\Structure(['id' => self::COMMUNITY]), 'name' => 'Automne', 'type' => Reference::PRIVATE, 'circuits' => [Reference::PRIVATE],
			'createdAt' => '2026-10-01 09:00:00', 'endsAt' => '2026-10-20', 'closedAt' => '2026-10-20 18:00:00', 'builtAt' => '2026-10-21 05:00:00', 'minimum' => 5,
			'departments' => [], 'organic' => FALSE, 'cSection' => new \Collection(), 'cSector' => new \Collection(),
			'cQuotationPublished' => $this->getQuotations(),
		]);

	}

	private function getPrices(): string {

		$zone = ['area' => (string)self::COMMUNITY, 'cQuotation' => $this->getQuotations(), 'cQuotationBelow' => new \Collection()];

		return new CollectUi()->getPrices(new \structure\Structure(['id' => self::COMMUNITY]), new \structure\Community(), $this->getCollect(['zone' => $zone, 'zones' => [$zone]]));

	}

	private function getPageMember(bool $contributor): string {

		return new CollectUi()->getPageMember(new \structure\Structure(['id' => self::COMMUNITY]), $this->getCollect([
			'eStructureOwn' => new \structure\Structure(), 'eStructureInput' => new \structure\Structure(), 'cStructureUser' => new \Collection(), 'cStructurePriced' => new \Collection(),
		]), $contributor, 5);

	}

	/** Les lignes de chaque intitulé de la tête : son nom, puis ce qu'il nomme dessous. */
	private function getHead(\Dom\HTMLDocument $document): array {

		return array_map(
			fn(\Dom\Element $cell) => array_values(array_filter(array_map(fn(\Dom\Node $node) => trim($node->textContent), iterator_to_array($cell->childNodes)), fn(string $text) => $text !== '')),
			iterator_to_array($document->querySelectorAll('.util-table-head > div'))
		);

	}

	/** Les valeurs de chaque rang du tableau, une par sélecteur, vides quand le téléphone ne les montre pas. */
	private function getRows(\Dom\HTMLDocument $document, string $table, array $selectors): array {

		return array_map(
			fn(\Dom\Element $row) => array_map(fn(string $selector) => $this->getPhoneText($row->querySelector($selector)), $selectors),
			iterator_to_array($document->querySelectorAll($table.' > .util-table-row'))
		);

	}

	private function getCells(\Dom\HTMLDocument $document): array {

		return array_map(
			fn(\Dom\Element $row) => array_map($this->getPhoneText(...), iterator_to_array($row->children)),
			iterator_to_array($document->querySelectorAll('.quotation-preview > .util-table-row'))
		);

	}

}
?>
