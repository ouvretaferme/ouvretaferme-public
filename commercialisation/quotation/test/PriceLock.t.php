<?php
namespace quotation;

/**
 * Deux envois simultanés d'une grille de prix, ou d'une confirmation, ne laissent qu'une ligne.
 *
 * Une écriture de prix ferme le prix ouvert d'une case et en ouvre un autre, une confirmation
 * cherche celle du jour avant d'en insérer une : la ligne qu'elles lisent se relit sous un verrou
 * pris avant toute lecture de leur transaction, celui de la réponse sans compte
 * (`ResponseLib::updatePrices()`) ou celui de la structure (`SuggestionLib::lock()`). Les prix en
 * attente d'une réponse vivent dans la session, que rien ne verrouille : un seul envoi les prend
 * (`ResponseLib::takePending()`).
 *
 * Une course ne se joue pas dans un seul processus. Le cas de la réponse la rejoue par ce qu'elle
 * laisse : une grille lue avant qu'un autre envoi écrive son prix. Les deux autres lisent l'ordre
 * des requêtes de l'écriture : le verrou, puis la lecture qu'il garde.
 *
 * Isolation : une transaction par méthode, annulée en tearDown(). F1 du décor partagé, G3 pour le
 * réseau de la réponse sans compte.
 *
 * Lancement : dev/test package=quotation file=PriceLock
 */
class PriceLockTest extends \catalog\CatalogFixtureTest {

	const SID_PREFIX = 'zztest-pricelock-';

	protected function getTransactionModel(): \ModuleModel {
		return new QuotationModel();
	}

	private function getStructureCommunity(): \structure\Structure {
		return \structure\StructureLib::getById(\structure\FixtureLib::G3);
	}

	/** Une réponse sans compte de G3, la collecte où elle répond et une cotation à remplir. */
	private function createResponse(): array {

		$eQuotation = $this->createQuotationBase('zzTest cotation du verrou de réponse', range(1, 12));

		$eResponse = new Response([
			'community' => $this->getStructureCommunity(),
			'name' => 'zzTest réponse du verrou',
			'email' => 'zztest.verrou.reponse@example.org',
			'legalPostcode' => '69003',
			'organic' => Response::YES,
		]);

		ResponseLib::create($eResponse);

		$eCollect = new Collect([
			'community' => $this->getStructureCommunity(),
			'name' => 'zzTest collecte du verrou',
			'departments' => [],
			'endsAt' => date('Y-m-d', \Clock::shift('+1 day')),
		]);

		CollectLib::create($eCollect);

		return [$eResponse, $eCollect, $eQuotation];

	}

	/** Autant de cotations de la grille de F1 que le plancher d'un envoi en demande. */
	private function createGridQuotations(string $name): \Collection {

		foreach(range(1, QuotationSetting::MINIMUM_PRICES) as $rank) {
			$this->createQuotationBase('zzTest cotation '.$rank.' '.$name, range(1, 12));
		}

		return SuggestionLib::getByStructure($this->eStructure)->slice(0, QuotationSetting::MINIMUM_PRICES);

	}

	/**
	 * Deux prix ouverts sur la même case, ouverts des jours précédents comme ceux que les
	 * courses d'avant le verrou ont laissés. `$owner` nomme la structure ou la réponse.
	 */
	private function createDuplicates(array $owner, Quotation $eQuotation): void {

		foreach([-3 => 2.8, -2 => 3.0] as $days => $price) {

			$eSuggestion = new Suggestion($owner + [
				'quotation' => $eQuotation,
				'type' => Suggestion::PRIVATE,
				'price' => $price,
				'startsAt' => date('Y-m-d', \Clock::shift($days.' days')),
				'endsAt' => SuggestionLib::getValidUntil(),
			]);

			SuggestionLib::create($eSuggestion);

		}

	}

	/** Les prix ouverts aujourd'hui sur une case. */
	private function countOpen(Quotation $eQuotation, string $type, \structure\Structure $eStructure = new \structure\Structure(), Response $eResponse = new Response()): int {

		$today = \Clock::date();

		return Suggestion::model()
			->whereStructure($eStructure, if: $eStructure->notEmpty())
			->whereResponse($eResponse, if: $eResponse->notEmpty())
			->whereQuotation($eQuotation)
			->whereType($type)
			->whereStartsAt('<=', $today)
			->whereEndsAt('>=', $today)
			->count();

	}

	/**
	 * La page lit la grille, un second envoi de la même réponse écrit son prix, puis le premier
	 * écrit : il ferme le prix que le second a ouvert au lieu d'en laisser deux ouverts.
	 */
	public function testResponseClosesThePriceWrittenMeanwhile(): void {

		[$eResponse, $eCollect, $eQuotation] = $this->createResponse();

		// La grille telle que la page l'a lue, avant que le second envoi écrive.
		$eQuotation['eQuotationSuggestionPrivate'] = new Suggestion();
		$eQuotation['eQuotationSuggestionPro'] = new Suggestion();
		$cQuotationRead = new \Collection([$eQuotation['id'] => $eQuotation]);

		// Le second envoi, validé avant le premier : il ouvre son prix la veille, pour que la
		// correction le borne au lieu de le supprimer, comme un prix d'un jour précédent.
		$eSuggestionMeanwhile = new Suggestion([
			'response' => $eResponse,
			'quotation' => $eQuotation,
			'type' => Suggestion::PRIVATE,
			'price' => 3.0,
			'startsAt' => date('Y-m-d', \Clock::shift('-1 day')),
			'endsAt' => SuggestionLib::getValidUntil(),
		]);

		SuggestionLib::create($eSuggestionMeanwhile);

		$queries = \Database::capture(fn() => ResponseLib::updatePrices($eResponse, $eCollect, $cQuotationRead, [
			'price' => [$eQuotation['id'].'_'.Suggestion::PRIVATE => '4.20'],
		]));

		$this->assertEquals(1, $this->countOpen($eQuotation, Suggestion::PRIVATE, eResponse: $eResponse), 'un seul prix ouvert sur la case');

		$lock = $this->findLock($queries, $eResponse);

		$this->assertTrue($lock !== NULL, 'la ligne de la réponse se verrouille : '.json_encode($queries));

		if($lock !== NULL) {
			$this->assertTrue(
				$this->findQuery($queries, fn(string $query) => preg_match('/^SELECT\b.*`'.Suggestion::model()->getTable().'`.*`response` = '.$eResponse['id'].'\b/i', $query) === 1, $lock + 1) !== NULL,
				'les prix ouverts se relisent derrière le verrou'
			);
		}

	}

	/**
	 * La grille d'une ferme relit ses prix ouverts derrière le verrou de la structure, dans la
	 * transaction qui les ferme et en ouvre d'autres.
	 */
	public function testGridReadsOpenPricesUnderStructureLock(): void {

		$cQuotation = $this->createGridQuotations('verrou de grille');

		$prices = [];

		foreach($cQuotation as $eQuotation) {
			$prices[$eQuotation['id'].'_'.Suggestion::PRIVATE] = '3.5';
		}

		SuggestionLib::updateFromInput($this->eStructure, ['price' => $prices]);

		foreach($prices as $key => $price) {
			$prices[$key] = '4.5';
		}

		$queries = \Database::capture(fn() => SuggestionLib::updateFromInput($this->eStructure, ['price' => $prices]));

		$eQuotation = $cQuotation->first();

		$this->assertEquals(1, $this->countOpen($eQuotation, Suggestion::PRIVATE, $this->eStructure), 'un seul prix ouvert sur la case corrigée');

		$lock = $this->findLock($queries, $this->eStructure);

		$this->assertTrue($lock !== NULL, 'la ligne de la structure se verrouille : '.json_encode($queries));

		if($lock !== NULL) {
			$this->assertTrue(
				$this->findQuery($queries, fn(string $query) => preg_match('/^SELECT\b.*`'.Suggestion::model()->getTable().'`.*`structure` = '.$this->eStructure['id'].'\b/i', $query) === 1, $lock + 1) !== NULL,
				'les prix ouverts se relisent derrière le verrou'
			);
		}

	}

	/**
	 * Une confirmation sans cotation échappe à l'unicité, MySQL tenant deux NULL pour distincts : la
	 * confirmation du jour se relit sous le verrou de la structure, et la seconde la remplace.
	 */
	public function testConfirmationReadsUnderStructureLock(): void {

		SubmissionLib::confirm($this->eStructure, new \Collection());

		$queries = \Database::capture(fn() => SubmissionLib::confirm($this->eStructure, new \Collection()));

		$this->assertEquals(1, Submission::model()
			->whereStructure($this->eStructure)
			->whereQuotation(NULL)
			->whereConfirmedAt(\Clock::date())
			->count(), 'une seule confirmation du jour');

		$lock = $this->findLock($queries, $this->eStructure);

		$this->assertTrue($lock !== NULL, 'la ligne de la structure se verrouille : '.json_encode($queries));

		if($lock !== NULL) {
			$this->assertTrue(
				$this->findQuery($queries, fn(string $query) => (
					str_contains($query, '`structure` = '.$this->eStructure['id']) and
					$this->isLock($query, Submission::model())
				), $lock + 1) !== NULL,
				'la confirmation du jour se relit en for-update derrière le verrou'
			);
		}

	}

	/**
	 * Une case que des écritures concurrentes d'avant le verrou ont doublée : la ferme vide le
	 * champ, et aucune des deux lignes ne reste ouverte, sans quoi la plus ancienne reviendrait
	 * dans sa grille.
	 */
	public function testGridClosesEveryOpenPriceOfTheCase(): void {

		$cQuotation = $this->createGridQuotations('doublon');

		$eQuotation = $cQuotation->first();

		$this->createDuplicates(['structure' => $this->eStructure], $eQuotation);

		$this->assertEquals(2, $this->countOpen($eQuotation, Suggestion::PRIVATE, $this->eStructure), 'la case porte deux prix ouverts');

		// Le prix en vente directe vidé, celui aux professionnels posé à sa place : l'envoi garde
		// le plancher des prix sans que la case vidée y compte.
		$prices = [$eQuotation['id'].'_'.Suggestion::PRO => '3.5'];

		foreach($cQuotation as $eQuotationGrid) {
			$prices[$eQuotationGrid['id'].'_'.Suggestion::PRIVATE] = $eQuotationGrid->is($eQuotation) ? '' : '3.5';
		}

		SuggestionLib::updateFromInput($this->eStructure, ['price' => $prices]);

		$this->assertEquals(0, $this->countOpen($eQuotation, Suggestion::PRIVATE, $this->eStructure), 'le champ vidé clôt les deux prix ouverts');

	}

	/** La même case doublée sur une réponse sans compte, vidée par son envoi suivant. */
	public function testResponseClosesEveryOpenPriceOfTheCase(): void {

		[$eResponse, $eCollect, $eQuotation] = $this->createResponse();

		$this->createDuplicates(['response' => $eResponse], $eQuotation);

		$this->assertEquals(2, $this->countOpen($eQuotation, Suggestion::PRIVATE, eResponse: $eResponse), 'la case porte deux prix ouverts');

		ResponseLib::updatePrices($eResponse, $eCollect, new \Collection([$eQuotation['id'] => $eQuotation]), []);

		$this->assertEquals(0, $this->countOpen($eQuotation, Suggestion::PRIVATE, eResponse: $eResponse), 'la grille vidée clôt les deux prix ouverts');

	}

	/** Les prix en attente se prennent une fois, et se rendent quand l'écriture échoue. */
	public function testPendingIsTakenOnce(): void {

		// La clé des prix en attente porte l'identifiant de session, vide en ligne de commande :
		// un identifiant propre au processus la tient hors des clés du produit et d'une autre
		// passe du même test, et `tearDown()` la rend.
		session_id(self::SID_PREFIX.getmypid());

		$eStructureCommunity = $this->getStructureCommunity();

		$this->assertTrue(ResponseLib::takePending($eStructureCommunity), 'le premier envoi prend les prix');
		$this->assertFalse(ResponseLib::takePending($eStructureCommunity), 'le second envoi ne les trouve plus');

		ResponseLib::releasePending($eStructureCommunity);

		$this->assertTrue(ResponseLib::takePending($eStructureCommunity), 'rendus, ils se reprennent');

	}

	public function tearDown(): void {

		if(str_starts_with(session_id(), self::SID_PREFIX)) {
			ResponseLib::releasePending($this->getStructureCommunity());
			session_id('');
		}

		parent::tearDown();

	}

}
?>
