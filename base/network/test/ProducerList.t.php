<?php
namespace network;

/**
 * La liste des fermes d'un réseau (`/groupe/{id}/membres/fermes`), la carte et les cartes de fermes qu'un producteur lit
 * (`/groupe/{id}/fermes`), et le retrait d'une ferme rattachée, dont la fiche passe parmi les anciennes
 * (`ProducerLib::synchronizeExclusion()`).
 *
 * Décor : celui de `ProducerDecorTest`. Les saisons du plan de culture se lisent dans des tables publiées la nuit, que la
 * base de dev porte ou non : le lien vers le plan se cherche sur la ferme, sans sa saison.
 *
 * Lancement : dev/test package=network file=ProducerList
 */
class ProducerListTest extends ProducerDecorTest {

	const PLACE = 'zzTest Saint-Amant';

	public function testPlaceComesFromTheFarmThenFromItsPostcode(): void {

		$this->setPlace(\structure\FixtureLib::F1, self::PLACE);
		$this->setPlace(\structure\FixtureLib::F2, NULL);

		$this->setStructure(\structure\FixtureLib::F1, ['legalPostcode' => '63450']);
		$this->setStructure(\structure\FixtureLib::F2, ['legalPostcode' => '63960']);

		$eProducerShared = $this->getProducer(\structure\FixtureLib::F1);
		$eProducerOther = $this->getProducer(\structure\FixtureLib::F2);
		$eProducerAlone = $this->createProducer('zzTest Sans compte', '63120');
		$eProducerBare = $this->createProducer('zzTest Sans rien', NULL);

		$document = $this->getList();

		$this->assertEquals(self::PLACE, $this->getCell($document, $eProducerShared, 'Lieu'), 'le lieu que la ferme a donné passe devant le code postal');
		$this->assertEquals('63960', $this->getCell($document, $eProducerOther, 'Lieu'), 'une ferme sans lieu garde son code postal');
		$this->assertEquals('63120', $this->getCell($document, $eProducerAlone, 'Lieu'), 'comme une ferme que le réseau a saisie');
		$this->assertEquals('—', $this->getCell($document, $eProducerBare, 'Lieu'), 'et sans l\'un ni l\'autre, un tiret');

		$names = fn(Producer $eProducer) => str_contains($this->getRow($document, $eProducer)->textContent, 'Sans compte');

		$this->assertEquals([FALSE, FALSE, TRUE], [$names($eProducerShared), $names($eProducerOther), $names($eProducerBare)], 'seule une ferme sans compte le dit');

	}

	/** « Ouvrir » et le bouton des cartes mènent au plan de culture, aussi pour qui gère la ferme et travaille d'habitude sur sa semaine. */
	public function testPlanLinkOpensTheSeriesOfWhoManagesTheFarm(): void {

		$eUser = $this->createMember('advisor', new \Collection([$this->eStructureNetwork]));

		// Hors build(), comme le pose `InviteLib::acceptMember()`.
		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUser,
			'structure' => new \structure\Structure(['id' => \structure\FixtureLib::F1]),
			'role' => \structure\RoleLib::getOne(\structure\StructureLib::getById(\structure\FixtureLib::F1), 'admin'),
			'status' => \structure\Member::IN
		]));

		$eProducer = $this->getProducer(\structure\FixtureLib::F1);
		$series = 'a[href^="/ferme/'.\structure\FixtureLib::F1.'/series"]';

		$this->assertTrue($this->under($eUser, fn() => \structure\StructureLib::getById(\structure\FixtureLib::F1)->canManage()), 'le cas : le conseiller gère aussi F1');
		$this->assertTrue($this->getRow($this->getList(eUser: $eUser), $eProducer)->querySelector($series) !== NULL, 'la liste ouvre les séries de F1');

		$eUser = $this->getUser(self::FARMER);
		$data = $this->openCommunity('fermes', $eUser);
		$cards = $this->under($eUser, fn() => new \structure\StructureNetworkUi()->getStructures($data->eStructure, $data->eCommunity, $data->cStructureMine, $data->cStructureProject, $data->cStructureMember, $data->eStructure->canManage(), $data->hasShareable, $data->hasProducer));

		$this->assertTrue(str_contains($cards, 'href="/ferme/'.\structure\FixtureLib::F1.'/series'), 'la carte de F1 aussi, pour le producteur qui la gère');

	}

	/** Un réseau qui ne demande pas l'accès aux plans de culture n'a rien à ouvrir ni à comparer. */
	public function testProductionShowsOnlyWhereTheNetworkAsks(): void {

		$eProducerShared = $this->getProducer(\structure\FixtureLib::F1);
		$eProducerOther = $this->getProducer(\structure\FixtureLib::F2);
		$eProducerAlone = $this->createProducer('zzTest Sans compte', '63120');

		$document = $this->getList();

		$this->assertTrue($this->getRow($document, $eProducerShared)->querySelector('a[href^="/ferme/'.\structure\FixtureLib::F1.'/"]') !== NULL, 'le plan de culture de F1, qui le partage, s\'ouvre');
		$this->assertEquals('Non partagé', $this->getCell($document, $eProducerOther, 'Plan de culture'), 'F2 ne partage pas le sien');
		$this->assertEquals('—', $this->getCell($document, $eProducerAlone, 'Plan de culture'), 'une ferme sans compte n\'a rien à accorder');

		$getBatch = fn(Producer $eProducer) => $this->getRow($document, $eProducer)->querySelector('input[name="batch[]"]')?->getAttribute('data-batch');

		$this->assertEquals(['accept-system accept-cultures', 'accept-system', NULL], [$getBatch($eProducerShared), $getBatch($eProducerOther), $getBatch($eProducerAlone)], 'une ferme rattachée se coche, et seule celle qui partage ouvre la comparaison des cultures');
		$this->assertTrue($document->querySelector('#batch-farm') !== NULL, 'et la barre de comparaison est là');

		$eCommunity = clone $this->eStructureNetwork->community();
		$eCommunity['shareProduction'] = new \Set();

		$eStructureQuiet = clone $this->eStructureNetwork;
		$eStructureQuiet['community'] = $eCommunity;

		$document = $this->getList($eStructureQuiet);

		$this->assertTrue($this->getRow($document, $eProducerShared) !== NULL, 'le témoin : la liste montre les mêmes fermes');
		$this->assertEquals(['Ferme', 'Lieu', 'Personnes', ''], $this->getHead($document), 'un réseau qui ne demande rien n\'a pas la colonne');
		$this->assertEquals([NULL, NULL], [$document->querySelector('input[name="batch[]"]'), $document->querySelector('#batch-farm')], 'ni case ni barre');

		$eProducerAlone['status'] = Producer::INACTIVE;
		ProducerLib::update($eProducerAlone, ['status']);

		$document = $this->getList(status: Producer::INACTIVE);

		$this->assertTrue($this->getRow($document, $eProducerAlone) !== NULL, 'le témoin : la liste des anciennes montre celle qui est partie');
		$this->assertEquals([['Ferme', 'Lieu', 'Personnes', ''], NULL], [$this->getHead($document), $document->querySelector('#batch-farm')], 'et n\'a rien à comparer non plus');

	}

	/** Le nombre de lectures ne suit pas celui des fermes. */
	public function testReadsDoNotGrowWithFarms(): void {

		$this->getProducer(\structure\FixtureLib::F1);
		$this->getProducer(\structure\FixtureLib::F2);

		$count = function(): int {

			$this->getList();

			// Ce que le premier passage garde de chaque ferme : sans l'oublier, une lecture par ferme ne se verrait plus.
			new \ReflectionProperty(\structure\AffiliationLib::class, 'cCommunityByStructure')->setValue(NULL, []);
			new \ReflectionProperty(\structure\Structure::class, 'sharedWithCommunity')->setValue(NULL, []);

			$before = \Database::getQueryCount();
			$this->getList();

			return \Database::getQueryCount() - $before;

		};

		$reads = $count();

		foreach([\structure\FixtureLib::F6, \structure\FixtureLib::F7, \structure\FixtureLib::F9, \structure\FixtureLib::F11] as $structure) {
			$this->affiliate($structure);
			$this->assertDecorPresent($this->getProducer($structure)->notEmpty(), 'la fiche de la ferme '.$structure.' dans G3');
		}

		$document = $this->under($this->getUser(self::ADVISOR), fn() => $this->getList());

		$this->assertEquals(5, $document->querySelectorAll('a[href^="/ferme/"]')->length, 'le cas : cinq fermes ouvrent leur plan de culture, contre une');
		$this->assertEquals($reads, $count(), 'autant de lectures à six fermes qu\'à deux');

	}

	/**
	 * Le réseau retire une ferme rattachée : la route est à qui l'administre, la fiche passe parmi les anciennes, celle
	 * qu'un autre réseau tient de la même ferme ne bouge pas, et la ferme qui revient retrouve la sienne.
	 */
	public function testExcludedFarmJoinsTheFormerOnes(): void {

		$eProducer = $this->getProducer(\structure\FixtureLib::F2);

		// Hors build() : la fiche appartient à un autre réseau, que l'administrateur ne tient pas.
		$eProducerElsewhere = new Producer([
			'community' => \structure\StructureLib::getById(\structure\FixtureLib::G7),
			'name' => 'zzTest Ailleurs',
			'structureProducer' => new \structure\Structure(['id' => \structure\FixtureLib::F2])
		]);
		ProducerLib::create($eProducerElsewhere);

		$eUserAdmin = $this->createMember('admin', new \Collection([$this->eStructureNetwork]));
		$selector = '[data-ajax="/structure/community:doExcludeStructure"][post-structure-producer="'.\structure\FixtureLib::F2.'"]';

		$this->assertEquals(NULL, $this->getList()->querySelector($selector), 'un conseiller n\'a pas le geste');
		$this->assertTrue($this->getList(eUser: $eUserAdmin)->querySelector($selector) !== NULL, 'un administrateur l\'a');

		$this->assertEquals(\NotAllowedAction::class, $this->exclude($this->getUser(self::ADVISOR)), 'la route refuse le conseiller');
		$this->assertEquals([TRUE, Producer::ACTIVE], [$this->isAffiliated(), $this->getStatus($eProducer)], 'et rien ne bouge');

		$this->assertEquals(\ReloadAction::class, $this->exclude($eUserAdmin), 'l\'administrateur retire la ferme');
		$this->assertEquals([FALSE, Producer::INACTIVE], [$this->isAffiliated(), $this->getStatus($eProducer)], 'elle n\'est plus rattachée, et sa fiche est parmi les anciennes');
		$this->assertEquals(Producer::ACTIVE, $this->getStatus($eProducerElsewhere), 'l\'autre réseau garde la sienne active');
		$this->assertEquals([FALSE, 'parmi les anciennes'], $this->getMarks($eProducer, Producer::INACTIVE), 'parmi les anciennes, sa marque suffit');

		[, $data] = $this->openPage('groupe/'.\structure\FixtureLib::G3.'/ferme/'.$eProducer['id'], ['id' => (string)\structure\FixtureLib::G3, 'producer' => (string)$eProducer['id']], $this->getUser(self::ADVISOR));
		$html = $this->under($this->getUser(self::ADVISOR), fn() => new ProducerUi()->getOne($data->eProducer));
		$this->assertTrue(str_contains($html, 'revient si la ferme est de nouveau partagée'), 'et sa fiche dit que c\'est son partage qui la ramène, pas l\'équipe');

		$this->affiliate(\structure\FixtureLib::F2);

		$this->assertEquals(Producer::ACTIVE, $this->getStatus($eProducer), 'la ferme qui revient retrouve sa fiche');
		$this->assertEquals([FALSE, ''], $this->getMarks($eProducer, Producer::ACTIVE), 'sans marque, dans la liste comme sur la fiche');

		\structure\AffiliationLib::removeStructure(new \structure\Structure(['id' => \structure\FixtureLib::F2]), $this->eStructureNetwork);

		$this->assertEquals([FALSE, Producer::ACTIVE], [$this->isAffiliated(), $this->getStatus($eProducer)], 'une ferme qui part d\'elle-même garde sa fiche active');
		$this->assertEquals([TRUE, 'Plus partagée'], $this->getMarks($eProducer, Producer::ACTIVE), 'qui dit qu\'elle n\'est plus partagée, dans la liste comme sur la fiche');

	}

	/** Dans un réseau, l'ancienne adresse de gestion mène l'équipe à la liste, un producteur à la carte. */
	public function testFormerManagePageRedirects(): void {

		$path = 'groupe/'.\structure\FixtureLib::G3.'/fermes/gerer';
		$input = ['id' => (string)\structure\FixtureLib::G3];

		$readers = [
			ProducerUi::urlList($this->eStructureNetwork) => $this->getUser(self::ADVISOR),
			\structure\StructureUi::urlCommunityFarms($this->eStructureNetwork) => $this->getUser(self::FARMER)
		];

		$this->assertEquals(2, count($readers), 'deux destinations');

		foreach($readers as $url => $eUser) {

			[$action] = $this->openPage($path, $input, $eUser);

			$this->assertEquals([\RedirectAction::class, $url], [get_class($action), new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action)], 'redirigé vers '.$url);

		}

		[$action] = $this->openPage('groupe/'.\structure\FixtureLib::G2.'/fermes/gerer', ['id' => (string)\structure\FixtureLib::G2], $this->getUser('decor.g2.enseignant@example.org'));

		$this->assertEquals(\CommunityAction::class, get_class($action), 'un centre de formation garde sa page');

	}

	/** Sur la carte et dans la liste des fermes, le nom ne mène à la fiche que pour qui peut l'ouvrir. */
	public function testMapLeadsToReadableSheetsOnly(): void {

		$this->setPlace(\structure\FixtureLib::F2, self::PLACE);

		$url = ProducerUi::url($this->getProducer(\structure\FixtureLib::F2));

		$readers = [
			'le conseiller, profil fermé' => [self::ADVISOR, \structure\Structure::NONE, $url],
			'un producteur, profil fermé' => [self::FARMER, \structure\Structure::NONE, ''],
			'un producteur, profil ouvert' => [self::FARMER, \structure\Structure::MEMBERS, $url]
		];

		foreach($readers as $label => [$email, $visibility, $expected]) {

			$this->setStructure(\structure\FixtureLib::F2, ['profileVisibility' => $visibility]);

			$eUser = $this->getUser($email);
			$data = $this->openCommunity('fermes', $eUser);

			$this->assertEquals($expected, $data->cStructureMember[\structure\FixtureLib::F2]['url'], $label);

			$popups = $this->under($eUser, fn() => $this->getPopups(new \structure\StructureNetworkUi()->getMap($data->cStructureLocated, $data->mapTotal)));
			$popups = array_values(array_filter($popups, fn(string $popup) => str_contains($popup, self::PLACE)));

			$this->assertEquals(1, count($popups), $label.' : un repère pour F2');

			preg_match_all('/href="([^"]*)"/', $popups[0] ?? '', $match);
			$this->assertEquals($expected === '' ? [] : [$expected], $match[1], $label.' : la bulle suit la même règle, et sans fiche à ouvrir n\'a aucun lien');

			$cards = $this->under($eUser, fn() => new \structure\StructureNetworkUi()->getStructures($data->eStructure, $data->eCommunity, $data->cStructureMine, $data->cStructureProject, $data->cStructureMember, $data->eStructure->canManage(), $data->hasShareable, $data->hasProducer, membersHead: '<div id="zzcarte"></div>'));

			$this->assertTrue(str_contains($cards, 'zzcarte'), $label.' : la carte est à l\'écran');
			$this->assertEquals($email === self::FARMER, str_contains($cards, self::PLACE), $label.' : les fermes et leur lieu ne la suivent que pour un producteur');

		}

	}

	private function getList(\structure\Structure $eStructure = new \structure\Structure(), string $status = Producer::ACTIVE, \user\User $eUser = new \user\User()): \Dom\HTMLDocument {

		$eStructure = $eStructure->empty() ? $this->eStructureNetwork : $eStructure;

		$html = $this->under(
			$eUser->empty() ? $this->getUser(self::ADVISOR) : $eUser,
			fn() => new ProducerUi()->getList($eStructure, ProducerLib::getByCommunity($eStructure, $status), ProducerLib::countByCommunity($eStructure), $status)
		);

		return \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);

	}

	private function getHead(\Dom\HTMLDocument $document): array {

		$head = [];

		foreach($document->querySelectorAll('.util-table-head > div') as $cell) {
			$head[] = trim($cell->textContent);
		}

		return $head;

	}

	private function getRow(\Dom\HTMLDocument $document, Producer $eProducer): ?\Dom\Element {
		return $document->querySelector('.util-list-subject a[href="'.ProducerUi::url($eProducer).'"]')?->closest('.util-table-row');
	}

	/** Ce que le rang d'une ferme porte sous cette colonne. La flèche du téléphone, sans en-tête, précède la dernière. */
	private function getCell(\Dom\HTMLDocument $document, Producer $eProducer, string $column): string {
		return trim($this->getRow($document, $eProducer)->children->item(array_search($column, $this->getHead($document), TRUE))->textContent);
	}

	private function getPopups(string $map): array {

		preg_match('/data-points="([^"]*)"/', $map, $match);

		return array_column(json_decode(html_entity_decode($match[1] ?? '[]'), TRUE), 'popup');

	}

	private function setStructure(int $structure, array $values): void {

		// Écriture directe sur le décor, sans l'empreinte ni le cache que pose `StructureLib::update()` : la liste et la
		// carte lisent une ferme par ses rattachements.
		\structure\Structure::model()
			->whereId($structure)
			->update($values);

	}

	private function createProducer(string $name, ?string $postcode): Producer {

		$eProducer = new Producer(['community' => $this->eStructureNetwork, 'name' => $name, 'postcode' => $postcode]);

		// Hors build() : le test veut ces valeurs exactes, code postal absent compris.
		ProducerLib::create($eProducer);

		return $eProducer;

	}

	/** La ferme rejoint G3 par un compte neuf qui l'administre, en partageant ce que le réseau demande. */
	private function affiliate(int $structure): void {

		$eStructure = \structure\StructureLib::getById($structure);
		$eUser = $this->createMember('member', new \Collection([$this->eStructureNetwork]));

		// Hors build(), comme le pose `InviteLib::acceptMember()`.
		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUser,
			'structure' => $eStructure,
			'role' => \structure\RoleLib::getOne($eStructure, 'admin'),
			'status' => \structure\Member::IN
		]));

		// Hors build() : `AffiliationLib::create()` vérifie lui-même le couple, et le test n'a pas de formulaire.
		\structure\AffiliationLib::create(new \structure\Affiliation([
			'user' => $eUser,
			'structureProducer' => $eStructure,
			'structureCommunity' => $this->eStructureNetwork
		]), ['shareProduction' => new \Set(\structure\Community::STAFF)]);

	}

	private function isAffiliated(): bool {
		return \structure\AffiliationLib::isAffiliated(new \structure\Structure(['id' => \structure\FixtureLib::F2]), $this->eStructureNetwork);
	}

	/** Le rang de la ferme dit-il « Plus partagée », et la marque que porte le titre de sa fiche. */
	private function getMarks(Producer $eProducer, string $status): array {

		$row = $this->getRow($this->getList(status: $status), $eProducer);
		$this->assertTrue($row !== NULL, 'le témoin : la liste montre la ferme');

		$eProducer = ProducerLib::getByIdForCommunity($this->eStructureNetwork, $eProducer['id']);
		$title = $this->under($this->getUser(self::ADVISOR), function() use($eProducer) {
			ProducerLib::fillSystem($this->eStructureNetwork, $eProducer);
			return new ProducerUi()->getTitle($eProducer);
		});

		return [
			str_contains($row->textContent, 'Plus partagée'),
			\Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$title.'</body></html>', LIBXML_NOERROR)->querySelector('.badge')?->textContent ?? ''
		];

	}

	private function getStatus(Producer $eProducer): string {
		return ProducerLib::getById($eProducer['id'])['status'];
	}

	/** « Retirer du réseau » posté pour F2 : la classe de ce que la route lève. */
	private function exclude(\user\User $eUser): string {

		return get_class($this->replayPage('structure/community:doExcludeStructure', NULL, 'POST', $eUser, [
			'id' => (string)$this->eStructureNetwork['id'],
			'structureProducer' => (string)\structure\FixtureLib::F2
		], rethrow: TRUE));

	}

}
?>
