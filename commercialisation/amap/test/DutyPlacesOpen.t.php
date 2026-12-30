<?php
namespace amap;

/**
 * Les places des permanences telles que chacun les lit, et ce que le bureau peut en retirer.
 *
 * 1. le planning envoyé appelait à « 1 place à pourvoir » sur une date où l'adhérent lisait
 *    « Inscriptions closes » ; il n'appelle plus que là où l'on peut encore s'inscrire ;
 * 2. sans aucune place ouverte, l'e-mail ne propose plus de s'inscrire ;
 * 3. quand le bureau inscrit seul, la clôture ne vaut pas : la place reste à pourvoir ;
 * 4. un poste de trois places et deux inscrits passait à une place sans un mot ; le refus dit combien
 *    de personnes y sont inscrites, et un poste déjà en surnombre se renomme encore ;
 * 5. la tuile de l'accueil proposait « Je m'inscris » sans dire à quel poste ;
 * 6. l'adhérent lisait un nombre de postes là où le bureau lit un nombre de places, puis un nombre qui
 *    comptait les dates closes ; il lit les places où il peut s'inscrire, ou que tout est clos ;
 * 7. le bureau ne trouvait « Désinscrire » que par l'engrenage : le nom de l'inscrit y mène, pour qui peut
 *    régler les postes ;
 * 8. la confirmation de « Désinscrire » taisait l'e-mail que reçoivent le bureau et les adhérents quand les
 *    inscriptions sont closes : elle nomme la personne et dit qui est prévenu, ou que personne ne l'est ;
 * 9. au téléphone, l'engrenage d'une date et la place libre se disputaient le doigt : le rang entier ouvre le
 *    menu de la date, et seule la place libre mène à l'inscription.
 *
 * Lancement : dev/test package=amap file=DutyPlacesOpen
 */
class DutyPlacesOpenTest extends DutyFixtureTest {

	public function testTheEmailCallsOnlyWhereSignupIsOpen(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->amap();

		[$eDutyClosed, $eDutyOpen] = $this->places($eStructure);

		$this->signupCustomer($eDutyClosed, $this->customer($eStructure, 'Basile', NULL));

		$content = $this->content($eStructure);

		$this->assertDecorPresent(str_contains($content, 'zzTest Accueil') and str_contains($content, 'zzTest Rangement'), 'le planning ne porte pas les deux postes du décor');

		$this->assertTrue(str_contains($content, '<b>zzTest Accueil</b><br/>Basile zzTest F3</li>'), 'une place d\'une date close est à pourvoir');
		$this->assertEquals(1, substr_count($content, s("Inscriptions closes")), 'la date close ne le dit pas, ou la date ouverte le dit');
		$this->assertTrue(str_contains($content, '<b>zzTest Rangement</b><br/>'.p("{value} place à pourvoir", "{value} places à pourvoir", 3).'</li>'), 'les places de la date ouverte ont disparu');
		$this->assertTrue(str_contains($content, s("Une place à pourvoir vous convient ?")), 'l\'e-mail ne propose plus de s\'inscrire');

		// Le poste ouvert pourvu, il ne reste que la place de la date close.
		DutyLib::delete($eDutyOpen, refuseIfTaken: FALSE);

		$content = $this->content($eStructure);

		$this->assertTrue(str_contains($content, s("Inscriptions closes")), 'le planning a perdu sa date close');
		$this->assertFalse(str_contains($content, s("Une place à pourvoir vous convient ?")), 'l\'e-mail propose de s\'inscrire quand rien n\'est ouvert');
		$this->assertFalse(str_contains($content, 'à pourvoir'), 'l\'e-mail annonce des places qu\'aucune date ne propose');

	}

	public function testTheOfficeStillCallsWhenItEnrollsAlone(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->amap();

		$this->places($eStructure);

		$eConfiguration = ConfigurationLib::readByStructure($eStructure);
		$eConfiguration['dutyMode'] = Configuration::OFFICE;
		ConfigurationLib::update($eConfiguration, ['dutyMode']);
		$this->forgetSeed();

		$content = $this->content($eStructure);

		$this->assertFalse(str_contains($content, s("Inscriptions closes")), 'la clôture de l\'inscription libre s\'applique au bureau');
		$this->assertTrue(str_contains($content, '<b>zzTest Accueil</b><br/>'.p("{value} place à pourvoir", "{value} places à pourvoir", 2).'</li>'), 'le bureau n\'appelle plus sur la date proche');

	}

	public function testAPostKeepsOnePlacePerPersonEnrolled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->amap();

		[, $eDuty] = $this->places($eStructure);

		$this->signupCustomer($eDuty, $this->customer($eStructure, 'Basile', NULL));
		$this->signupCustomer($eDuty, $this->customer($eStructure, 'Agathe', NULL));

		$this->assertEquals('Duty::places.filled', $this->resize($eDuty, 1), 'le poste passe sous ses deux inscrits');
		$this->assertEquals(3, $this->read($eDuty)['places'], 'le refus a écrit');

		$fw = new \FailWatch();
		DutyLib::getById($eDuty['id'])->build(['places'], ['places' => 1], new \PropertyList('update'));

		$this->assertTrue(str_starts_with((string)($fw->format()[0][1] ?? ''), '2 '), 'le refus ne dit pas combien de personnes sont inscrites');

		$this->assertEquals(NULL, $this->resize($eDuty, 2), 'le poste ne descend pas jusqu\'à ses inscrits');
		$this->assertEquals(2, $this->read($eDuty)['places']);

		// La liste du collectif peut mettre un poste en surnombre : il se renomme sans se redimensionner.
		$eDuty['places'] = 1;
		DutyLib::update($eDuty, ['places']);

		$this->assertEquals(NULL, $this->resize($eDuty, 1, 'zzTest Rangement du soir'), 'un poste en surnombre ne se renomme plus');
		$this->assertEquals('zzTest Rangement du soir', $this->read($eDuty)['name']);

	}

	public function testTheMemberReadsThePostAndThePlaces(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->amap();

		[, $eDutyOpen] = $this->places($eStructure);

		$eCustomer = $this->customer($eStructure, 'Basile', self::EMAIL_EMPLOYEE);
		\selling\CustomerLib::associateUser($eCustomer, $this->getUser($this->userEmployee));

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$home = html_entity_decode($this->renderRoute('amap/'.$eStructure['id']), ENT_QUOTES);

		$this->assertTrue(str_contains($home, 'zzTest Rangement <a href="'.VolunteerUi::url($eStructure).'"'), 'la tuile de l\'accueil ne nomme pas le poste');
		$this->assertFalse(str_contains($home, 'zzTest Accueil <a'), 'la tuile propose un poste dont les inscriptions sont closes');

		$closed = s("Les inscriptions sont closes pour les distributions à venir.");

		// Trois places au rangement ; les deux de l'accueil sont closes.
		$duties = $this->duties($eStructure);

		$this->assertTrue(str_contains($duties, p("Il reste {value} place à pourvoir sur les distributions à venir.", "Il reste {value} places à pourvoir sur les distributions à venir.", 3)), 'l\'adhérent ne lit pas le nombre de places où il peut s\'inscrire');
		$this->assertFalse(str_contains($duties, $closed), 'tout se dit clos alors qu\'une date est ouverte');

		// Le poste ouvert retiré, il ne reste que les places de la date close.
		$this->connect(self::USER);
		DutyLib::delete($eDutyOpen, refuseIfTaken: FALSE);

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$duties = $this->duties($eStructure);

		$this->assertTrue(str_contains($duties, $closed), 'l\'adhérent ne lit pas que les inscriptions sont closes');
		$this->assertFalse(str_contains($duties, 'Il reste '), 'l\'adhérent lit des places où il ne peut plus s\'inscrire');
		$this->assertFalse(str_contains($duties, s("Toutes les permanences des distributions à venir sont assurées.")), 'des places closes se disent assurées');

	}

	public function testTheNameLeadsToThePost(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->amap();

		[, $eDuty] = $this->places($eStructure);

		$this->signupCustomer($eDuty, $this->customer($eStructure, 'Basile', NULL));

		$link = '<a href="'.DutyUi::urlUpdate($eDuty, NULL).'">Basile zzTest F3</a>';

		$this->assertTrue(str_contains($this->cells($eDuty), $link), 'le nom de l\'inscrit ne mène pas à son poste');

		// Sans le droit de régler les postes, le planning se lit et n'ouvre rien.
		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$cells = $this->cells($eDuty);

		$this->assertTrue(str_contains($cells, 'Basile zzTest F3'), 'le planning a perdu son inscrit');
		$this->assertFalse(str_contains($cells, $link), 'le nom mène à un poste que cette personne ne peut pas modifier');

	}

	public function testTheWithdrawalSaysWhoIsTold(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->amap();

		[$eDutyClosed, $eDutyOpen] = $this->places($eStructure);

		$this->signupCustomer($eDutyClosed, $this->customer($eStructure, 'Basile', NULL));
		$this->signupCustomer($eDutyOpen, $this->customer($eStructure, 'Colette', NULL));

		$this->assertEquals('Désinscrire Basile zzTest F3 de ce poste ? Le bureau et les adhérents seront prévenus par e-mail.', $this->withdrawConfirm($eDutyClosed), 'inscriptions closes, la confirmation tait l\'e-mail qui part');
		$this->assertEquals('Désinscrire Colette zzTest F3 de ce poste ? Personne ne sera prévenu par e-mail.', $this->withdrawConfirm($eDutyOpen), 'inscriptions ouvertes, la confirmation annonce un e-mail qui ne part pas');

	}

	public function testTheRowOpensTheMenuAndThePlaceTheSignup(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->amap();

		[, $eDuty] = $this->places($eStructure);

		$row = $this->row($eDuty);

		$this->assertTrue($row->classList->contains('util-table-row-open'), 'le rang d\'une date n\'ouvre rien au téléphone');
		$this->assertEquals(1, $row->querySelectorAll('.util-table-row-menu')->length, 'le rang n\'ouvre pas le menu de la date');

		$link = $row->querySelector('a[href="'.VolunteerUi::urlCreate($eDuty, 'duty', NULL).'"]');

		$this->assertTrue($link !== NULL and str_contains($link->innerHTML, '3&nbsp;places à pourvoir'), 'la place libre n\'est pas elle-même le lien de l\'inscription');

		// Sans le droit de régler les postes, le rang n'a pas de menu à ouvrir.
		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$row = $this->row($eDuty);

		$this->assertEquals([FALSE, 0], [$row->classList->contains('util-table-row-open'), $row->querySelectorAll('.util-table-row-menu')->length], 'le rang ouvre un menu à qui ne règle pas les postes');

	}

	/** Le rang de la date du poste, tel que la personne connectée le lit sur le planning. */
	private function row(Duty $eDuty): \Dom\Element {

		$cDistribution = DutyLib::getPlanning(DistributionLib::getByAmap($eDuty['distribution']['amap']));
		$h = DutyUi::getDate($cDistribution[$eDuty['distribution']['id']], DutyLib::getColumns($cDistribution), NULL);

		return \Dom\HTMLDocument::createFromString('<table>'.$h.'</table>', LIBXML_NOERROR)->querySelector('tr');

	}

	/** La question que pose « Désinscrire » au panneau du poste, tel que sa page le prépare. */
	private function withdrawConfirm(Duty $eDuty): string {

		$action = $this->executePageAction('amap/duty:update', ['id' => $eDuty['id']], 'GET');
		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		return \Dom\HTMLDocument::createFromString(new DutyUi()->update($data->e, NULL)->body, LIBXML_NOERROR)
			->querySelector('a[data-ajax="/amap/volunteer:doDelete"]')
			->getAttribute('data-confirm');

	}

	/** « Mes permanences » de la personne connectée. */
	private function duties(\structure\Structure $eStructure): string {
		return html_entity_decode($this->renderRoute(substr(VolunteerUi::url($eStructure), 1)), ENT_QUOTES);
	}

	/**
	 * Deux dates en inscription libre, close cinq jours avant : l'accueil dans trois jours, de deux places,
	 * et le rangement dans dix jours, de trois places.
	 */
	private function places(\structure\Structure $eStructure): array {

		$cDistribution = $this->seasonNear($eStructure, [3, 10]);

		$eConfiguration = ConfigurationLib::readByStructure($eStructure);
		$eConfiguration['dutyMode'] = Configuration::FREE;
		$eConfiguration['dutySignupDays'] = 5;
		ConfigurationLib::update($eConfiguration, ['dutyMode', 'dutySignupDays']);
		$this->forgetSeed();

		[$eDistributionClosed, $eDistributionOpen] = $this->ranked($cDistribution);

		return [
			$this->duty($eDistributionClosed, 'zzTest Accueil', 2),
			$this->duty($eDistributionOpen, 'zzTest Rangement', 3)
		];

	}

	/** Le texte du planning que le bureau envoie. */
	private function content(\structure\Structure $eStructure): string {

		return html_entity_decode(DutyUi::getCampaignContent(
			$eStructure,
			ConfigurationLib::readByStructure($eStructure),
			DutyLib::getToSend(DutyLib::getPlanning(DistributionLib::getByAmap($eStructure)))
		), ENT_QUOTES);

	}

	/** Le nom du refus d'un poste enregistré depuis son panneau, NULL quand il passe. */
	private function resize(Duty $eDuty, int $places, ?string $name = NULL): ?string {

		[, $fail] = $this->executePage('amap/duty:doUpdate', [
			'id' => $eDuty['id'],
			'name' => $name ?? $eDuty['name'],
			'places' => $places
		]);

		return $fail;

	}

	private function read(Duty $eDuty): Duty {
		return Duty::model()
			->select(['name', 'places'])
			->whereId($eDuty)
			->get();
	}

	/** Les cases de la date du poste, sur le planning du bureau. */
	private function cells(Duty $eDuty): string {

		$cDistribution = DutyLib::getPlanning(DistributionLib::getByAmap($eDuty['distribution']['amap']));

		return html_entity_decode(DutyUi::getDateCells($cDistribution[$eDuty['distribution']['id']], DutyLib::getColumns($cDistribution), NULL), ENT_QUOTES);

	}

}
