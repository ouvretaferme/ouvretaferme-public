<?php
namespace quotation;

/**
 * La sélection de masse de l'onglet Cotations d'un réseau : la saison des cotations cochées
 * (`community:updateSeasonCollection`, `community:doUpdateSeasonCollection`), leur état
 * (`community:doUpdateExclusionCollection`) et leur suppression (`community:doDeleteQuotationCollection`).
 * L'ajout d'une cotation s'y éprouve aussi, pour la filière sur laquelle l'onglet s'ouvre ensuite.
 *
 * Ce qui est tenu ici :
 *
 *   - une saison donnée à une sélection mêlée s'écrit sur la cotation du réseau elle-même et dans la ligne
 *     du réseau pour une cotation générale, qui n'en garde aucune quand la saison égale la générale ;
 *   - le panneau coche la saison commune aux cotations cochées, aucun mois quand elles diffèrent ;
 *   - désactiver puis activer une sélection change l'état de chaque cotation pour ce réseau seul, et la saison
 *     qu'il a donnée reste ;
 *   - chaque geste de la barre ne vise que les cotations qu'il change ;
 *   - la suppression d'une sélection mêlée ne retire que les cotations du réseau ;
 *   - un identifiant d'un autre réseau ou forgé, une cotation d'une filière désactivée, refusent toute la
 *     sélection, sans rien écrire ;
 *   - un membre du réseau qui ne l'administre pas ne règle ni ne supprime rien, et ni son conseiller ni
 *     l'administrateur d'un autre réseau n'y change l'état d'une cotation.
 *
 * Le réseau est G7 de `structure\FixtureLib`, comme `CommunityQuotationSeasonTest`, G3 sert d'autre réseau.
 * Les deux cotations générales se posent dans la transaction (`QuotationBaseFixture`), puis se relisent
 * par le catalogue de G7, qui dit qu'aucune filière désactivée ne les verrouille. Tout s'écrit dans la
 * transaction de chaque méthode, annulée à la fin.
 *
 * Lancement : dev/test package=quotation file=CommunityQuotationBatch
 */
class CommunityQuotationBatchTest extends ResponseRouteTest {

	const ADMIN = 'decor.g7.admin@example.org';

	/** Membre de G3, que `addMember()` fait entrer dans G7 sans l'administrer. */
	const MEMBER = 'decor.f1.admin@example.org';

	/** Hors de G7, que `addMember()` fait administrer G3. */
	const ADMIN_OTHER = 'decor.f1.planning@example.org';

	const UPDATE = 'quotation/community:updateSeasonCollection';

	const DO_UPDATE = 'quotation/community:doUpdateSeasonCollection';

	const DO_UPDATE_EXCLUSION = 'quotation/community:doUpdateExclusionCollection';

	const DO_DELETE = 'quotation/community:doDeleteQuotationCollection';

	protected function getNetwork(): \structure\Structure {
		return \structure\StructureLib::getById(\structure\FixtureLib::G7);
	}

	private function getNetworkOther(): \structure\Structure {
		return \structure\StructureLib::getById(\structure\FixtureLib::G3);
	}

	/**
	 * Deux cotations générales de saisons partielles et différentes, posées dans la transaction et relues
	 * par le catalogue de G7, qui n'en rend que ce qu'aucune filière désactivée ne verrouille.
	 */
	private function getGenerals(): \Collection {

		$cQuotation = new \Collection();

		foreach(['zzTest générale de mai à octobre' => [5, 6, 7, 8, 9, 10], 'zzTest générale de mars à mai' => [3, 4, 5]] as $name => $seasonMonths) {
			$eQuotation = $this->createQuotationBase($name, $seasonMonths);
			$cQuotation[$eQuotation['id']] = $eQuotation;
		}

		return CommunityLib::getCatalog($this->getNetwork())
			->find(fn(Quotation $eQuotation) => (
				$cQuotation->offsetExists($eQuotation['id']) and
				$eQuotation['locked'] === FALSE
			), preserveKeys: FALSE);

	}

	private function createNetworkQuotation(\structure\Structure $eStructureCommunity, string $name, Sector $eSector = new Sector()): Quotation {

		CommunityLib::createQuotation($eStructureCommunity, [
			'name' => $name,
			'unit' => CommunityLib::getUnits()->first()['id'],
			'sector' => $eSector->empty() ? SectorLib::getByCommunity($eStructureCommunity)->first()['id'] : $eSector['id'],
		]);

		return Quotation::model()
			->select(['id', 'community', 'name', 'seasonMonths'])
			->whereCommunity($eStructureCommunity)
			->whereName($name)
			->get();

	}

	private function ids(array $quotations): array {
		return array_map(fn(Quotation $eQuotation) => (string)$eQuotation['id'], $quotations);
	}

	private function updateSeason(array $quotations, array $months, string $email = self::ADMIN): array {

		return $this->callRoute('POST', self::DO_UPDATE, $this->getUser($email), post: [
			'id' => (string)$this->getNetwork()['id'],
			'ids' => $this->ids($quotations),
			'seasonMonths' => array_merge([''], array_map(strval(...), $months)),
		]);

	}

	private function delete(array $quotations, string $email = self::ADMIN): array {

		return $this->callRoute('POST', self::DO_DELETE, $this->getUser($email), post: [
			'id' => (string)$this->getNetwork()['id'],
			'ids' => $this->ids($quotations),
		]);

	}

	private function updateExclusion(array $quotations, bool $active, string $email = self::ADMIN): array {

		return $this->callRoute('POST', self::DO_UPDATE_EXCLUSION, $this->getUser($email), post: [
			'id' => (string)$this->getNetwork()['id'],
			'ids' => $this->ids($quotations),
			'active' => $active ? '1' : '0',
		]);

	}

	/**
	 * Les cotations que le réseau a désactivées parmi celles qu'on nomme, dans leur ordre.
	 */
	private function getExcluded(array $quotations, \structure\Structure $eStructureCommunity): array {

		$cCommunityQuotation = CommunityQuotation::model()
			->select(['quotation'])
			->whereCommunity($eStructureCommunity)
			->whereExcluded(TRUE)
			->getCollection();

		return array_values(array_intersect($this->ids($quotations), $cCommunityQuotation->getColumnCollection('quotation')->getIds()));

	}

	/**
	 * La saison que le réseau a donnée à une cotation générale, NULL sans ligne ou sans saison.
	 */
	private function getLineSeason(Quotation $eQuotation): ?array {

		$eCommunityQuotation = CommunityQuotation::model()
			->select(['seasonMonths'])
			->whereCommunity($this->getNetwork())
			->whereQuotation($eQuotation)
			->get();

		return $eCommunityQuotation->empty() ? NULL : $eCommunityQuotation['seasonMonths'];

	}

	/**
	 * `[statut, saison]` de la cotation elle-même.
	 */
	private function readQuotation(Quotation $eQuotation): array {

		$eQuotation = Quotation::model()
			->select(['status', 'seasonMonths'])
			->whereId($eQuotation)
			->get();

		return [$eQuotation['status'], $eQuotation['seasonMonths']];

	}

	/**
	 * Un mois qui n'est dans la saison générale d'aucune des deux cotations, sinon le premier hors de la première.
	 */
	private function getMonthOff(Quotation $eQuotationFirst, Quotation $eQuotationSecond): int {

		$months = array_diff(range(1, 12), $eQuotationFirst['seasonMonths'], $eQuotationSecond['seasonMonths']);

		return ($months !== []) ? array_values($months)[0] : array_values(array_diff(range(1, 12), $eQuotationFirst['seasonMonths']))[0];

	}

	/**
	 * Fait entrer un compte du décor dans un réseau, sous le rôle nommé.
	 */
	private function addMember(\structure\Structure $eStructureCommunity, string $email, string $role): bool {

		$eRole = \structure\RoleLib::getOne($eStructureCommunity, $role);
		$eUser = $this->getUser($email);

		if($this->assertDecorPresent($eRole->notEmpty() and $eUser->notEmpty(), 'le rôle '.$role.' du réseau et le compte '.$email) === FALSE) {
			return FALSE;
		}

		// Hors build(), dispense des .t.php : son étape known refuserait un rôle d'une autre structure, et $eRole est lu sur ce réseau juste au-dessus
		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUser,
			'structure' => $eStructureCommunity,
			'role' => $eRole,
			'status' => \structure\Member::IN
		]));

		$this->forgetMemoization();

		return TRUE;

	}

	public function testSeasonOnMixedSelection(): void {

		$cQuotationGeneral = $this->getGenerals();

		if($this->assertDecorPresent($cQuotationGeneral->count() === 2, 'deux cotations générales actives de G7, de saisons partielles et différentes') === FALSE) {
			return;
		}

		[$eQuotationFirst, $eQuotationSecond] = [$cQuotationGeneral[0], $cQuotationGeneral[1]];
		$eQuotationOwn = $this->createNetworkQuotation($this->getNetwork(), 'zzTest sélection, saison du réseau');

		$monthOff = $this->getMonthOff($eQuotationFirst, $eQuotationSecond);
		$selection = [$eQuotationFirst, $eQuotationSecond, $eQuotationOwn];

		[$action, $data] = $this->callRoute('GET', self::UPDATE, $this->getUser(self::ADMIN), get: ['id' => (string)$this->getNetwork()['id'], 'ids' => $this->ids($selection)]);

		$this->assertEquals(\ViewAction::class, $action, 'le panneau s\'ouvre sur la sélection');
		$this->assertEquals(3, $data->cQuotation->count(), 'avec ses trois cotations');
		$this->assertEquals([], $data->seasonMonths, 'des saisons différentes ne cochent aucun mois');

		[$action] = $this->updateSeason($selection, [$monthOff]);

		$this->assertEquals(\ReloadAction::class, $action, 'la saison de la sélection est enregistrée');
		$this->assertEquals([Quotation::ACTIVE, [$monthOff]], $this->readQuotation($eQuotationOwn), 'la cotation du réseau prend la saison pour elle-même');
		$this->assertEquals([$monthOff], $this->getLineSeason($eQuotationFirst), 'la première cotation générale la prend pour le réseau');
		$this->assertEquals([$monthOff], $this->getLineSeason($eQuotationSecond), 'la seconde aussi');
		$this->assertEquals([Quotation::ACTIVE, $eQuotationFirst['seasonMonths']], $this->readQuotation($eQuotationFirst), 'la cotation générale garde sa saison générale');

		[, $data] = $this->callRoute('GET', self::UPDATE, $this->getUser(self::ADMIN), get: ['id' => (string)$this->getNetwork()['id'], 'ids' => $this->ids($selection)]);

		$this->assertEquals([$monthOff], $data->seasonMonths, 'une saison commune coche ses mois dans le panneau');

		// La saison générale de la première, donnée à elle et à la cotation du réseau.
		[$action] = $this->updateSeason([$eQuotationFirst, $eQuotationOwn], $eQuotationFirst['seasonMonths']);

		$this->assertEquals(\ReloadAction::class, $action, 'la seconde saison est enregistrée');
		$this->assertEquals(NULL, $this->getLineSeason($eQuotationFirst), 'la cotation générale qui retrouve sa saison générale n\'en garde aucune pour le réseau');
		$this->assertEquals([Quotation::ACTIVE, $eQuotationFirst['seasonMonths']], $this->readQuotation($eQuotationOwn), 'la cotation du réseau prend les mêmes mois');
		$this->assertEquals([$monthOff], $this->getLineSeason($eQuotationSecond), 'la cotation hors de la sélection garde la saison du réseau');

		$this->assertEquals([\FailAction::class, 'Quotation::seasonMonths.empty'], $this->updateSeason($selection, []), 'aucun mois coché est refusé');
		$this->assertEquals([\FailAction::class, 'CommunityQuotation::seasonMonths.empty'], $this->updateSeason([$eQuotationSecond], []), 'sur une cotation générale seule aussi');
		$this->assertEquals([$monthOff], $this->getLineSeason($eQuotationSecond), 'et rien n\'est écrit');

	}

	public function testExclusionOnMixedSelection(): void {

		$cQuotationGeneral = $this->getGenerals();

		if($this->assertDecorPresent($cQuotationGeneral->count() === 2, 'deux cotations générales actives de G7') === FALSE) {
			return;
		}

		[$eQuotationFirst, $eQuotationSecond] = [$cQuotationGeneral[0], $cQuotationGeneral[1]];
		$eQuotationOwn = $this->createNetworkQuotation($this->getNetwork(), 'zzTest sélection, état du réseau');
		$eQuotationOut = $this->createNetworkQuotation($this->getNetwork(), 'zzTest sélection, hors de la sélection');

		$all = [$eQuotationFirst, $eQuotationSecond, $eQuotationOwn, $eQuotationOut];
		$monthOff = $this->getMonthOff($eQuotationFirst, $eQuotationSecond);

		$this->updateSeason([$eQuotationFirst], [$monthOff]);

		// L'autre réseau a désactivé la seconde de son côté
		CommunityLib::updateExclusion($this->getNetworkOther(), ['quotation' => $eQuotationSecond['id']], FALSE);

		$this->assertEquals([], $this->getExcluded($all, $this->getNetwork()), 'au départ, tout est actif pour le réseau');

		[$action] = $this->updateExclusion([$eQuotationFirst, $eQuotationOwn], FALSE);

		$this->assertEquals(\ReloadAction::class, $action, 'la désactivation passe');
		$this->assertEquals($this->ids([$eQuotationFirst, $eQuotationOwn]), $this->getExcluded($all, $this->getNetwork()), 'les deux cotations cochées sont désactivées, et elles seules');
		$this->assertEquals([$monthOff], $this->getLineSeason($eQuotationFirst), 'la saison du réseau reste');

		// Une sélection qui mêle les deux états
		[$action] = $this->updateExclusion([$eQuotationFirst, $eQuotationSecond, $eQuotationOwn], FALSE);

		$this->assertEquals(\ReloadAction::class, $action, 'une sélection déjà désactivée en partie passe');
		$this->assertEquals($this->ids([$eQuotationFirst, $eQuotationSecond, $eQuotationOwn]), $this->getExcluded($all, $this->getNetwork()), 'et tout y est désactivé');

		[$action] = $this->updateExclusion([$eQuotationFirst, $eQuotationSecond], TRUE);

		$this->assertEquals(\ReloadAction::class, $action, 'l\'activation passe');
		$this->assertEquals($this->ids([$eQuotationOwn]), $this->getExcluded($all, $this->getNetwork()), 'les deux cotations cochées sont de nouveau actives, l\'autre reste désactivée');
		$this->assertEquals([$monthOff], $this->getLineSeason($eQuotationFirst), 'avec la saison que le réseau leur avait donnée');
		$this->assertEquals($this->ids([$eQuotationSecond]), $this->getExcluded($all, $this->getNetworkOther()), 'l\'autre réseau garde la sienne désactivée');
		$this->assertEquals(Quotation::ACTIVE, $this->readQuotation($eQuotationOwn)[0], 'une cotation désactivée n\'est pas supprimée');

	}

	/**
	 * La barre poste à chaque geste les seules cases qui portent son test : sans eux, « Activer » se montrerait sur
	 * une sélection déjà active.
	 */
	public function testBatchTestsFollowState(): void {

		$cQuotationGeneral = $this->getGenerals();

		if($this->assertDecorPresent($cQuotationGeneral->count() === 2, 'deux cotations générales actives de G7') === FALSE) {
			return;
		}

		$eQuotationOwn = $this->createNetworkQuotation($this->getNetwork(), 'zzTest sélection, gestes de la barre');

		$this->updateExclusion([$cQuotationGeneral[0], $eQuotationOwn], FALSE);

		$getTests = fn(Quotation $eQuotation) => explode(' ', new CommunityUi()->getQuotationBatch(CommunityLib::getCatalog($this->getNetwork(), $eQuotation)->first()));

		$this->assertEquals(['accept-season', 'accept-activate'], $getTests($cQuotationGeneral[0]), 'une cotation générale désactivée s\'active');
		$this->assertEquals(['accept-season', 'accept-deactivate'], $getTests($cQuotationGeneral[1]), 'une cotation générale active se désactive');
		$this->assertEquals(['accept-season', 'accept-activate', 'accept-delete'], $getTests($eQuotationOwn), 'celle du réseau se supprime aussi');

	}

	public function testLockedSectorIsRefused(): void {

		$cSector = SectorLib::getByCommunity($this->getNetwork())->find(fn(Sector $eSector) => $eSector['community']->empty(), preserveKeys: FALSE);

		if($this->assertDecorPresent($cSector->count() > 1, 'deux filières de Ouvretaferme actives pour G7') === FALSE) {
			return;
		}

		$eQuotationOpen = $this->createNetworkQuotation($this->getNetwork(), 'zzTest sélection, filière active');
		$eQuotationLocked = $this->createNetworkQuotation($this->getNetwork(), 'zzTest sélection, filière désactivée', $cSector[1]);

		SectorLib::disable($this->getNetwork(), $cSector[1]);

		$this->assertEquals(\NotExpectedAction::class, $this->updateExclusion([$eQuotationOpen, $eQuotationLocked], FALSE)[0], 'une cotation d\'une filière désactivée refuse toute la sélection');
		$this->assertEquals([], $this->getExcluded([$eQuotationOpen, $eQuotationLocked], $this->getNetwork()), 'et rien n\'est écrit');

		$this->assertEquals(\ReloadAction::class, $this->updateExclusion([$eQuotationOpen], FALSE)[0], 'sans elle, la même sélection passe');

	}

	/**
	 * La filière se choisit dans le panneau d'ajout : l'onglet s'ouvre ensuite sur elle, et non sur celle d'où
	 * l'administrateur est parti.
	 */
	public function testCreateOpensChosenSector(): void {

		$cSector = SectorLib::getByCommunity($this->getNetwork());

		if($this->assertDecorPresent($cSector->count() > 1, 'deux filières actives pour G7') === FALSE) {
			return;
		}

		$eSector = $cSector->last();

		[$action, $url] = $this->callRoute('POST', 'quotation/community:doCreateQuotation', $this->getUser(self::ADMIN), post: [
			'id' => (string)$this->getNetwork()['id'],
			'name' => 'zzTest ajout, filière choisie',
			'unit' => (string)CommunityLib::getUnits()->first()['id'],
			'plant' => '',
			'sector' => (string)$eSector['id'],
			'seasonMonths' => array_merge([''], array_map(strval(...), range(1, 12))),
		]);

		$this->assertEquals(\RedirectAction::class, $action, 'l\'ajout passe');
		$this->assertEquals(CommunityUi::urlTab($this->getNetwork(), 'quotations').'?sector='.$eSector['id'].'&success=quotation\\Community::quotationCreated', $url, 'l\'onglet s\'ouvre sur la filière choisie');

	}

	public function testDeleteMixedSelection(): void {

		$cQuotationGeneral = $this->getGenerals();

		if($this->assertDecorPresent($cQuotationGeneral->notEmpty(), 'une cotation générale active de G7, de saison partielle') === FALSE) {
			return;
		}

		$eQuotationGeneral = $cQuotationGeneral->first();
		$eQuotationOwn = $this->createNetworkQuotation($this->getNetwork(), 'zzTest sélection, suppression une');
		$eQuotationOwnOther = $this->createNetworkQuotation($this->getNetwork(), 'zzTest sélection, suppression deux');

		$generalBefore = $this->readQuotation($eQuotationGeneral);

		[$action] = $this->delete([$eQuotationGeneral, $eQuotationOwn, $eQuotationOwnOther]);

		$this->assertEquals(\ReloadAction::class, $action, 'la suppression passe');
		$this->assertEquals(Quotation::INACTIVE, $this->readQuotation($eQuotationOwn)[0], 'la première cotation du réseau part');
		$this->assertEquals(Quotation::INACTIVE, $this->readQuotation($eQuotationOwnOther)[0], 'la seconde aussi');
		$this->assertEquals($generalBefore, $this->readQuotation($eQuotationGeneral), 'la cotation générale reste');

		[$action] = $this->delete([$eQuotationGeneral]);

		$this->assertEquals(\NotExpectedAction::class, $action, 'une sélection sans cotation du réseau ne supprime rien');
		$this->assertEquals($generalBefore, $this->readQuotation($eQuotationGeneral), 'et la cotation générale ne change pas');

	}

	public function testForeignQuotationIsRefused(): void {

		$eQuotationOwn = $this->createNetworkQuotation($this->getNetwork(), 'zzTest sélection, la sienne');
		$eQuotationOther = $this->createNetworkQuotation($this->getNetworkOther(), 'zzTest sélection, autre réseau');
		$eQuotationForged = new Quotation(['id' => (int)Quotation::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'] + 1000]);

		$before = [$this->readQuotation($eQuotationOwn), $this->readQuotation($eQuotationOther)];

		foreach([
			'une cotation d\'un autre réseau' => $eQuotationOther,
			'un identifiant forgé' => $eQuotationForged,
		] as $case => $eQuotationForeign) {

			$this->assertEquals(\NotExpectedAction::class, $this->updateSeason([$eQuotationOwn, $eQuotationForeign], [3])[0], $case.' refuse la saison de toute la sélection');
			$this->assertEquals(\NotExpectedAction::class, $this->delete([$eQuotationOwn, $eQuotationForeign])[0], $case.' refuse la suppression de toute la sélection');
			$this->assertEquals(\NotExpectedAction::class, $this->updateExclusion([$eQuotationOwn, $eQuotationForeign], FALSE)[0], $case.' refuse la désactivation de toute la sélection');

			[$action] = $this->callRoute('GET', self::UPDATE, $this->getUser(self::ADMIN), get: ['id' => (string)$this->getNetwork()['id'], 'ids' => $this->ids([$eQuotationOwn, $eQuotationForeign])]);
			$this->assertEquals(\NotExpectedAction::class, $action, $case.' n\'ouvre pas le panneau');

		}

		$this->assertEquals($before, [$this->readQuotation($eQuotationOwn), $this->readQuotation($eQuotationOther)], 'aucune des deux cotations ne change');
		$this->assertEquals([], $this->getExcluded([$eQuotationOwn, $eQuotationOther], $this->getNetwork()), 'ni l\'état de la sienne');

		$this->assertEquals(\NotExpectedAction::class, $this->delete([])[0], 'une sélection vide est refusée');

	}

	public function testMemberWithoutRightIsRefused(): void {

		if($this->addMember($this->getNetwork(), self::MEMBER, 'member') === FALSE) {
			return;
		}

		$eQuotationOwn = $this->createNetworkQuotation($this->getNetwork(), 'zzTest sélection, membre sans droit');
		$before = $this->readQuotation($eQuotationOwn);

		$this->assertEquals(\NotAllowedAction::class, $this->updateSeason([$eQuotationOwn], [3], self::MEMBER)[0], 'un simple membre ne règle pas la saison');
		$this->assertEquals(\NotAllowedAction::class, $this->delete([$eQuotationOwn], self::MEMBER)[0], 'ni ne supprime');
		$this->assertEquals(\NotAllowedAction::class, $this->updateExclusion([$eQuotationOwn], FALSE, self::MEMBER)[0], 'ni ne désactive');
		$this->assertEquals([], $this->getExcluded([$eQuotationOwn], $this->getNetwork()), 'la cotation reste active');

		[$action] = $this->callRoute('GET', self::UPDATE, $this->getUser(self::MEMBER), get: ['id' => (string)$this->getNetwork()['id'], 'ids' => $this->ids([$eQuotationOwn])]);
		$this->assertEquals(\NotAllowedAction::class, $action, 'ni n\'ouvre le panneau');

		$this->assertEquals($before, $this->readQuotation($eQuotationOwn), 'la cotation ne change pas');

	}

	/**
	 * L'état d'une cotation, demandé par le conseiller du réseau et par l'administrateur d'un autre.
	 */
	public function testAdvisorAndAdminOfAnotherNetworkAreRefused(): void {

		if(
			$this->addMember($this->getNetwork(), self::MEMBER, 'advisor') === FALSE or
			$this->addMember($this->getNetworkOther(), self::ADMIN_OTHER, 'admin') === FALSE
		) {
			return;
		}

		$eQuotationOwn = $this->createNetworkQuotation($this->getNetwork(), 'zzTest sélection, conseiller et autre réseau');

		$this->assertEquals(\NotAllowedAction::class, $this->updateExclusion([$eQuotationOwn], FALSE, self::MEMBER)[0], 'le conseiller du réseau ne désactive rien');
		$this->assertEquals(\NotAllowedAction::class, $this->updateExclusion([$eQuotationOwn], FALSE, self::ADMIN_OTHER)[0], 'ni l\'administrateur d\'un autre réseau');
		$this->assertEquals([], $this->getExcluded([$eQuotationOwn], $this->getNetwork()), 'la cotation reste active');

		$this->assertEquals(\ReloadAction::class, $this->updateExclusion([$eQuotationOwn], FALSE)[0], 'le même envoi passe pour l\'administrateur du réseau');

	}

}
?>
