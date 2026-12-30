<?php
namespace quotation;

/**
 * Ce que les Résultats d'une collecte terminée disent de ses prix (décidé le 2026-12-24) :
 * 1. le nombre de fermes comptées, et parmi elles celles qui n'ont pas répondu, une réponse que le réseau a retirée depuis
 *    comprise, et sans les fermes hors réseau ;
 * 2. les réglages qui les ont calculés, ceux de la collecte et non ceux du réseau ;
 * 3. ni fermes comptées ni réglages quand la collecte n'a pas gardé ses réponses, et rien à modifier ;
 * 4. le geste qui change les réglages jusqu'à l'envoi du relevé, plus après ;
 * 5. les fermes de la mercuriale générale à part, quand la collecte les inclut ;
 * 6. sans prix publié, les fermes comptées sans réglages, avec le geste qui les change.
 *
 * La collecte passe par l'arrêté et le gel de ses nuits, comme dans `CollectFreezeTest`, puis se lit par sa route.
 * Décor : `CommunityDecorTest`, une transaction par méthode.
 *
 * Lancement : dev/test package=quotation file=CollectResults
 */
class CollectResultsTest extends CommunityDecorTest {

	/** Une date sans aucun arrêté réel, comme dans `CollectFreezeTest` : `computeDay()` efface la journée qu'il écrit. */
	const DATE = '2020-02-11';

	/** Une ferme hors de toute base réelle : aucune lecture de cet écran n'ouvre sa fiche. */
	const STRUCTURE_OUTSIDE = 999643;

	private Quotation $eQuotation;

	private function getDate(int $days): string {
		return date('Y-m-d', strtotime(self::DATE.' + '.$days.' days'));
	}

	/** Une réponse sans compte et son prix, qui répond ou non à cette collecte. */
	private function respond(Collect $eCollect, string $name, bool $answer): Response {

		// Sans build(), dispense des .t.php : le décor veut exactement ces valeurs.
		$eResponse = new Response([
			'community' => $this->eStructureNetwork,
			'name' => 'zzTest résultats '.$name,
			'email' => 'zztest.resultats.'.$name.'@example.org',
			'legalPostcode' => '69003',
			'legalCountry' => \user\Country::model()->select(['id', 'code'])->whereCode('FR')->get(),
			'organic' => Response::YES,
		]);

		ResponseLib::create($eResponse);

		// Sans build() : il jugerait un prix saisi, que le test fixe à une valeur valide
		SuggestionLib::create(new Suggestion([
			'response' => $eResponse,
			'quotation' => $this->eQuotation,
			'type' => Suggestion::PRIVATE,
			'price' => 3.0,
			'startsAt' => \Clock::date(),
			'endsAt' => SuggestionLib::getValidUntil(),
		]));

		if($answer) {
			CollectResponseLib::answer($eCollect, $eResponse);
			// `answer()` date par le `NOW()` de la base, que l'heure figée ne déplace pas.
			CollectResponse::model()
				->whereCollect($eCollect)
				->whereResponse($eResponse)
				->update(['answeredAt' => \Clock::datetime()]);
		}

		return $eResponse;

	}

	/**
	 * Six fermes comptées pour un seuil de cinq : quatre ont répondu, dont une ferme rattachée, et deux n'ont que des prix
	 * donnés avant, dont l'autre ferme rattachée. Rend la collecte et la réponse sans compte qui n'a pas répondu.
	 */
	private function start(): array {

		$this->setClock(self::DATE.' 12:00:00');

		$this->eQuotation = $this->createQuotationBase('zzTest résultats', range(1, 12));

		$eCollect = $this->seedCollect(self::DATE, TRUE, 'zzTest collecte résultats');

		foreach(['une', 'deux', 'trois'] as $name) {
			$this->respond($eCollect, $name, TRUE);
		}

		$eResponseSilent = $this->respond($eCollect, 'silence', FALSE);

		$this->createPrice($this->producers[self::NAME_PRODUCER_FIRST], $this->eQuotation);
		$this->createPrice($this->producers[self::NAME_PRODUCER_SECOND], $this->eQuotation);
		SubmissionLib::confirm($this->producers[self::NAME_PRODUCER_SECOND], new \Collection());

		$this->computeAt($this->getDate(2));

		// Le produit écrit cette table par insertion de collection, jamais par build() : le prix d'une ferme du dehors
		ReferenceDailyLib::create(new ReferenceDaily([
			'date' => self::DATE,
			'structure' => new \structure\Structure(['id' => self::STRUCTURE_OUTSIDE]),
			'response' => new Response(),
			'quotation' => $this->eQuotation,
			'type' => ReferenceDaily::PRIVATE,
			'level' => ReferenceDaily::DEPARTMENT,
			'area' => '69',
			'organic' => ReferenceDaily::YES,
			'productPrice' => 3.0,
		]));

		$this->setClock($this->getDate(3).' 00:05:00');
		$this->freezeInTransaction();

		return [CollectLib::getByIdForCommunity($this->eStructureNetwork, $eCollect['id']), $eResponseSilent];

	}

	/** La passe de 04 h 20, à l'heure réelle pour son calcul, comme `CollectFreezeTest::computeAt()`. */
	private function computeAt(string $date): void {

		$this->setClock($date.' 04:20:00');
		$arrested = ReferenceLib::getCurrentDate();

		\Clock::reset();
		ReferenceLib::computeDay($arrested);

	}

	/** Les Résultats, lus par l'administrateur du réseau : la donnée de la page, `$changes` posés dessus, et ce qu'elle rend. */
	private function read(Collect $eCollect, array $changes = []): array {

		$data = $this->callRoute($this->eUserAdmin, $this->getPath().'/collecte/'.$eCollect['id']);

		$this->assertEquals(\CommunityAction::class, $data->action, 'les Résultats se rendent');

		foreach($changes as $property => $value) {
			$data->eCollect[$property] = $value;
		}

		return [$data->eCollect, new CollectUi()->getResults($data->eStructure, $data->eCommunity, $data->eCollect)];

	}

	private function hasRebuild(string $h): bool {
		return str_contains($h, 'href="/quotation/community:rebuildCollect?id='.$this->eStructureNetwork['id'].'&collect=');
	}

	/**
	 * Un seul calcul de la nuit pour les trois lectures, qui se suivent sur la même collecte : il lit toute la base de
	 * dev et fait presque toute la durée de ce test.
	 */
	public function testTheResultsReadTheCollectAsItWasCalculated(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[$eCollect, $eResponseSilent] = $this->start();

		$this->assertEquals(1, CollectDaily::model()->whereCollect($eCollect)->whereStructure(self::STRUCTURE_OUTSIDE)->count(), 'le cas : la ferme hors réseau est dans la copie');

		[$eCollectRead] = $this->read($eCollect);

		$this->assertEquals(4, $eCollectRead['answers']['answered'], 'le cas : quatre fermes ont répondu');
		$this->assertEquals(['priced' => 6, 'reused' => 2], $eCollectRead['contributors'], 'six fermes du réseau comptées, dont deux par des prix donnés avant');

		ResponseLib::delete($eResponseSilent);

		[$eCollectRead] = $this->read($eCollect);

		$this->assertFalse($eCollectRead['respondents'] === [], 'le témoin : l\'écran a encore ses fermes');
		$this->assertEquals(['priced' => 6, 'reused' => 2], $eCollectRead['contributors'], 'retirée du réseau depuis, une réponse compte toujours dans ces prix');

		$this->readOutside($eCollect);
		$this->readWithoutPrices($eCollect);
		$this->readSettings($eCollect);
		$this->readWithoutAnswers($eCollect);

	}

	/** Le relevé reconstruit avec les réglages du panneau : ceux de `$changes`, et les autres tels qu'ils se lisent. */
	private function rebuild(Collect $eCollect, array $changes): void {

		[$eCollectRead] = $this->read($eCollect);

		$this->assertTrue(CollectLib::rebuild($eCollectRead, $changes + $eCollectRead['settings']), 'le relevé se reconstruit');

	}

	/** Les fermes de la mercuriale générale comptent en plus de celles du réseau, et ne s'annoncent que si elles comptent. */
	private function readOutside(Collect $eCollect): void {

		$this->rebuild($eCollect, ['outside' => 1]);

		[$eCollectRead, $h] = $this->read($eCollect);

		$this->assertEquals([1, 6], [$eCollectRead['outsideStructures'], $eCollectRead['contributors']['priced']], 'la ferme du dehors compte, et n\'est pas dans les six du réseau');
		$this->assertTrue(str_contains($h, s("Une ferme de la mercuriale générale compte en plus.")), 'elle s\'annonce à part');

		// Sans build(), dispense des .t.php : la même collecte sans aucune ferme du dehors
		Collect::model()->update($eCollect, ['outsideStructures' => 0]);

		[, $h] = $this->read($eCollect);

		$this->assertFalse(str_contains($h, 'mercuriale générale'), 'aucune ne compte, rien ne l\'annonce');

		$this->rebuild($eCollect, ['outside' => 0]);

	}

	/** Sans prix publié, il n'y a pas de prix écartés à expliquer, et changer les réglages peut encore en publier. */
	private function readWithoutPrices(Collect $eCollect): void {

		$this->rebuild($eCollect, ['minimum' => 7]);

		[$eCollectRead, $h] = $this->read($eCollect);

		$this->assertTrue($eCollectRead['cQuotationPublished']->empty(), 'le cas : aucun prix');
		$this->assertEquals(6, $eCollectRead['contributors']['priced'], 'le témoin : six fermes comptées');
		$this->assertFalse(str_contains($h, s("Il faut au moins {value} fermes pour publier un prix.", 7)), 'les réglages ne se lisent pas');
		$this->assertTrue($this->hasRebuild($h), 'et se changent encore');

		[, $h] = $this->read($eCollect, ['contributors' => ['priced' => 0, 'reused' => 0]]);

		$this->assertTrue($this->hasRebuild($h), 'même quand le réseau a exclu toutes ses fermes : celles du dehors peuvent publier un prix');

		$this->rebuild($eCollect, ['minimum' => 5]);

	}

	/** Les réglages montrés sont ceux de la collecte, et se changent tant que le relevé n'est pas parti. */
	private function readSettings(Collect $eCollect): void {

		// Sans build(), dispense des .t.php : le réseau change ses réglages après le calcul de cette collecte
		\structure\Community::model()->whereStructure($this->eStructureNetwork)->update(['quotationMinimum' => 17, 'quotationTrimLow' => 23]);
		ReferenceLib::forgetCommunities();

		[$eCollectRead, $h] = $this->read($eCollect);

		$this->assertEquals([5, 10], [$eCollectRead['settings']['minimum'], $eCollectRead['settings']['trimLow']], 'les réglages qui ont calculé ces prix, pas ceux du réseau aujourd\'hui');
		$this->assertTrue($this->hasRebuild($h), 'le relevé n\'est pas parti : ses réglages se changent');

		// Sans build(), dispense des .t.php : l'état d'une collecte dont le relevé est parti
		Collect::model()->update($eCollect, ['reportedAt' => \Clock::datetime()]);

		[, $h] = $this->read($eCollect);

		$this->assertFalse($this->hasRebuild($h), 'parti, ils ne se changent plus');

	}

	/** Une collecte qui n'a pas gardé ses réponses ne montre aucun réglage : ceux d'aujourd'hui n'ont pas calculé ses prix. */
	private function readWithoutAnswers(Collect $eCollect): void {

		// Sans build(), dispense des .t.php : une collecte gelée avant que ses réponses ne soient conservées, relevé pas parti
		Collect::model()->update($eCollect, ['reportedAt' => NULL, 'minimum' => NULL, 'trimLow' => NULL, 'trimHigh' => NULL, 'ratioHigh' => NULL, 'ratioLow' => NULL]);

		[$eCollectRead, $h] = $this->read($eCollect);

		$this->assertTrue($eCollectRead['cQuotationPublished']->notEmpty(), 'le cas : elle a des prix');
		$this->assertFalse($this->hasRebuild($h), 'rien à recalculer');
		$this->assertFalse(str_contains($h, s("Il faut au moins {value} fermes pour publier un prix.", $eCollectRead['settings']['minimum'])), 'le seuil du réseau aujourd\'hui ne se donne pas pour le sien');

	}

}
?>
