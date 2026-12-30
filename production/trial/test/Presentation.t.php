<?php
namespace trial;

/**
 * La présentation publique d'un essai et ses financeurs : qui les écrit, le plafond des financeurs, la date
 * de publication que la clôture pose et que la réouverture garde, et ce que la page publique accepte de montrer.
 *
 * Lancement : dev/test package=trial file=Presentation
 */
class PresentationTest extends SaisieDecorTest {

	/**
	 * Seul l'auteur de l'essai écrit sa description, son réglage public et ses financeurs : le reste de l'équipe garde
	 * les autres réglages, et un membre n'écrit rien.
	 */
	public function testRights(): void {

		$eTrial = $this->createTrial();

		$this->assertTrue($eTrial['createdBy']->is($this->eUserStaff), 'l\'essai porte son auteur');
		$this->assertTrue($eTrial->canWritePresentation(), 'l\'auteur écrit la présentation');
		$this->assertPresentationProperties(TRUE, TrialLib::getPropertiesUpdate()($eTrial), 'le panneau de l\'auteur');
		$this->assertPresentationProperties(TRUE, TrialLib::getPropertiesUpdate('invitation')($eTrial), 'l\'étape 2 de l\'auteur', ['funders']);

		$this->addStaff($this->eUserOutside);
		$this->setUser($this->eUserOutside);

		$eTrial = TrialLib::getById($eTrial['id']);

		$this->assertTrue($eTrial->canWrite(), 'un autre administrateur règle l\'essai');
		$this->assertFalse($eTrial->canWritePresentation(), 'mais pas sa présentation');
		$this->assertPresentationProperties(FALSE, TrialLib::getPropertiesUpdate()($eTrial), 'le panneau d\'un autre administrateur');
		$this->assertPresentationProperties(FALSE, TrialLib::getPropertiesUpdate('invitation')($eTrial), 'l\'étape 2 d\'un autre administrateur', ['funders']);

		$eFunder = $this->createFunder($eTrial, 'Région', asAuthor: TRUE);
		$this->setUser($this->eUserOutside);
		$this->assertFalse(FunderLib::getByTrial($eTrial)[$eFunder['id']]->canWrite(), 'un autre administrateur ne touche pas aux financeurs, logo compris');

		$this->setUser($this->eUserMember);
		$this->assertFalse(TrialLib::getById($eTrial['id'])->canWritePresentation(), 'un membre n\'écrit rien');
		$this->assertPresentationProperties(FALSE, TrialLib::getPropertiesUpdate()(TrialLib::getById($eTrial['id'])), 'le panneau vu par un membre');

		// La route d'ajout d'un financeur (`funder.p.php`), jouée sous chacun : rien ne s'écrit. L'auteur, joué
		// d'abord, prouve que la route répond.
		$this->setUser($this->eUserStaff);
		$this->assertTrue($this->runPage('trial/funder:doCreate', ['id' => $eTrial['id'], 'name' => 'Département']) instanceof \ViewAction, 'l\'auteur ajoute un financeur par la route');

		foreach([
			[$this->eUserOutside, 'un autre administrateur'],
			[$this->eUserMember, 'un membre hors de l\'équipe'],
		] as [$eUser, $who]) {

			$this->setUser($eUser);
			$action = $this->runPage('trial/funder:doCreate', ['id' => $eTrial['id'], 'name' => 'Financeur de '.$who]);

			$this->assertTrue($action instanceof \NotAllowedAction, $who.' : funder:doCreate est refusé, lu : '.get_class($action));
			$this->assertEquals(['Région', 'Département'], array_values(FunderLib::getByTrial($eTrial)->getColumn('name')), $who.' : aucun financeur ne s\'ajoute');

		}

	}

	public function testFundersMax(): void {

		$eTrial = $this->createTrial();

		for($position = 0; $position < TrialSetting::FUNDERS_MAX; $position++) {
			$this->createFunder($eTrial, 'Financeur '.$position);
		}

		$fw = new \FailWatch();
		$eFunder = new Funder(['trial' => $eTrial]);
		$eFunder->build(FunderLib::getPropertiesCreate(), ['name' => 'Un de trop']);
		FunderLib::create($eFunder);
		$this->assertTrue($fw->has('Funder::trial.max'), 'l\'ajout au plafond est refusé');
		$this->assertEquals(TrialSetting::FUNDERS_MAX, FunderLib::getByTrial($eTrial)->count(), 'rien n\'est écrit');

		// Un nom laissé dans la ligne d'ajout compte comme un financeur de plus.
		$fw = new \FailWatch();
		FunderLib::buildForTrial($eTrial, $this->getInput(FunderLib::getByTrial($eTrial), ['new' => 'Un de trop']));
		$this->assertTrue($fw->has('Funder::trial.max'), 'le formulaire de l\'essai ne passe pas le plafond');

	}

	/**
	 * L'ajout se juge sur l'essai lu avant la transaction (`funder.p.php`), puis l'essai se relit sous le verrou
	 * (`FunderLib::create()`). Un essai clôturé entre les deux garde sa présentation ouverte à l'auteur, comme le
	 * panneau (`TrialLib::update()`) : l'ajout passe, et l'essai reste clôturé. Un essai supprimé entre les deux ne
	 * reçoit rien.
	 */
	public function testFunderAfterConcurrentChange(): void {

		$eTrialRead = TrialLib::getById($this->createOpenTrial()['id']);

		TrialLib::close(TrialLib::getById($eTrialRead['id']));

		$this->assertTrue($eTrialRead->isOpen(), 'l\'essai lu avant la clôture se croit en cours');

		$fw = new \FailWatch();
		$eFunder = new Funder(['trial' => $eTrialRead]);
		$eFunder->build(FunderLib::getPropertiesCreate(), ['name' => 'Région']);
		FunderLib::create($eFunder);

		$this->assertTrue($fw->ok(), 'l\'ajout passe sur l\'essai clôturé, lu : '.json_encode($fw->get()));
		$this->assertTrue($eTrialRead->isClosed(), 'le statut relu sous le verrou arrive sur l\'essai');
		$this->assertEquals(['Région'], array_values(FunderLib::getByTrial($eTrialRead)->getColumn('name')), 'le financeur est écrit');
		$this->assertTrue(TrialLib::getById($eTrialRead['id'])->isClosed(), 'l\'essai reste clôturé');

		$eTrialRead = TrialLib::getById($this->createTrial()['id']);

		TrialLib::delete(TrialLib::getById($eTrialRead['id']));

		$fw = new \FailWatch();
		$eFunder = new Funder(['trial' => $eTrialRead]);
		$eFunder->build(FunderLib::getPropertiesCreate(), ['name' => 'Région']);
		FunderLib::create($eFunder);

		$this->assertTrue($fw->has('Funder::trial.check'), 'l\'essai supprimé depuis la lecture refuse l\'ajout');
		$this->assertEquals(0, FunderLib::getByTrial($eTrialRead)->count(), 'rien n\'est écrit');

	}

	/**
	 * L'ordre posté est celui de la poignée ; un financeur retiré part ; un nom tapé s'ajoute ; un financeur ajouté
	 * depuis un autre panneau, que le formulaire ne connaît pas, reste derrière les rangs postés.
	 */
	public function testFundersSave(): void {

		$eTrial = $this->createTrial();

		$eFunderA = $this->createFunder($eTrial, 'A');
		$eFunderB = $this->createFunder($eTrial, 'B');
		$eFunderC = $this->createFunder($eTrial, 'C');
		$this->createFunder($eTrial, 'Ajouté ailleurs');

		$fw = new \FailWatch();

		$eTrial = TrialLib::getById($eTrial['id']);
		$eTrial->build(['funders'], ['funders' => [
			'id' => [$eFunderB['id'] => $eFunderB['id'], $eFunderA['id'] => $eFunderA['id']],
			'name' => [$eFunderB['id'] => '  B   renommé ', $eFunderA['id'] => 'A'],
			'removed' => [$eFunderC['id']],
			'new' => 'D',
		]]);
		TrialLib::update($eTrial, ['funders']);

		$this->assertTrue($fw->ok(), 'lu : '.json_encode($fw->get()));
		$this->assertEquals(['B renommé', 'A', 'Ajouté ailleurs', 'D'], array_values(FunderLib::getByTrial($eTrial)->getColumn('name')), 'ordre posté, C retiré, celui d\'un autre panneau gardé, D ajouté, espaces resserrés');

		// Un envoi qui ne poste pas la liste ne touche à rien.
		$eTrial = TrialLib::getById($eTrial['id']);
		$eTrial->build(['funders'], []);
		TrialLib::update($eTrial, ['funders']);
		$this->assertEquals(4, FunderLib::getByTrial($eTrial)->count(), 'sans liste, les financeurs restent');

	}

	/**
	 * Un nom déjà sur l'essai est refusé partout où un financeur prend un nom : l'ajout seul, le nom tapé puis
	 * enregistré avec le panneau, le renommage d'un rang, et un nom qu'un autre panneau a pris depuis. Casse et
	 * accents ne distinguent pas deux noms. Un refus n'écrit rien, ni les financeurs ni le reste de l'essai.
	 */
	public function testFundersDuplicate(): void {

		$eTrial = $this->createTrial();

		$eFunderA = $this->createFunder($eTrial, 'Région Occitanie');
		$eFunderB = $this->createFunder($eTrial, 'Fondation');

		// L'ajout seul, envoyé deux fois.
		$fw = new \FailWatch();
		$eFunder = new Funder(['trial' => TrialLib::getById($eTrial['id'])]);
		$eFunder->build(FunderLib::getPropertiesCreate(), ['name' => 'Région Occitanie']);
		FunderLib::create($eFunder);
		$this->assertTrue($fw->has('Funder::name.duplicate'), 'ajout en double, lu : '.json_encode($fw->get()));

		$posted = fn(array $names, string $new = '') => ['funders' => [
			'id' => [$eFunderA['id'] => $eFunderA['id'], $eFunderB['id'] => $eFunderB['id']],
			'name' => $names,
			'new' => $new,
		]];

		foreach([
			'le nom tapé puis enregistré' => $posted([$eFunderA['id'] => 'Région Occitanie', $eFunderB['id'] => 'Fondation'], 'region occitanie'),
			'le renommage d\'un rang' => $posted([$eFunderA['id'] => 'Région Occitanie', $eFunderB['id'] => 'RÉGION occitanie']),
		] as $case => $input) {

			$fw = new \FailWatch();

			$eTrialUpdated = TrialLib::getById($eTrial['id']);
			$eTrialUpdated->build(['presentation', 'funders'], $input + ['presentation' => '<p>Écrite avec le refus</p>']);
			TrialLib::update($eTrialUpdated, ['presentation', 'funders']);

			$this->assertTrue($fw->has('Trial::funders.duplicate'), $case.', lu : '.json_encode($fw->get()));
			$this->assertEquals(['Région Occitanie', 'Fondation'], array_values(FunderLib::getByTrial($eTrial)->getColumn('name')), $case.' : les financeurs restent');
			$this->assertEquals(NULL, TrialLib::getById($eTrial['id'])['presentation'], $case.' : la description ne s\'écrit pas');

		}

		// Un autre panneau ajoute « Fondation Terre » entre l'ouverture et l'enregistrement de celui-ci.
		$fw = new \FailWatch();

		$eTrialUpdated = TrialLib::getById($eTrial['id']);
		$eTrialUpdated->build(['funders'], $posted([$eFunderA['id'] => 'Région Occitanie', $eFunderB['id'] => 'Fondation'], 'Fondation Terre'));
		$this->createFunder($eTrial, 'Fondation terre');
		TrialLib::update($eTrialUpdated, ['funders']);

		$this->assertTrue($fw->has('Trial::funders.duplicate'), 'nom pris par un autre panneau, lu : '.json_encode($fw->get()));
		$this->assertEquals(['Région Occitanie', 'Fondation', 'Fondation terre'], array_values(FunderLib::getByTrial($eTrial)->getColumn('name')));

		// La casse ne distingue pas deux noms à l'ajout seul.
		$fw = new \FailWatch();
		$eFunder = new Funder(['trial' => TrialLib::getById($eTrial['id'])]);
		$eFunder->build(FunderLib::getPropertiesCreate(), ['name' => 'RÉGION occitanie']);
		FunderLib::create($eFunder);
		$this->assertTrue($fw->has('Funder::name.duplicate'), 'casse, lu : '.json_encode($fw->get()));

		// Un accent décomposé ne distingue pas deux noms, à l'ajout seul comme à l'enregistrement.
		$fw = new \FailWatch();
		$eFunder = new Funder(['trial' => TrialLib::getById($eTrial['id'])]);
		$eFunder->build(FunderLib::getPropertiesCreate(), ['name' => \Normalizer::normalize('Région Occitanie', \Normalizer::FORM_D)]);
		FunderLib::create($eFunder);
		$this->assertTrue($fw->has('Funder::name.duplicate'), 'accent décomposé, lu : '.json_encode($fw->get()));

		// La ponctuation distingue deux noms, à l'enregistrement comme à l'ajout seul.
		$this->createFunder($eTrial, 'Région Occitanie !');

		$fw = new \FailWatch();

		$eTrialUpdated = TrialLib::getById($eTrial['id']);
		$eTrialUpdated->build(['funders'], $posted([$eFunderA['id'] => 'Région Occitanie', $eFunderB['id'] => 'Fondation']));
		TrialLib::update($eTrialUpdated, ['funders']);

		$this->assertTrue($fw->ok(), 'ponctuation, lu : '.json_encode($fw->get()));

		// Échanger deux noms reste permis.
		$fw = new \FailWatch();

		$eTrialUpdated = TrialLib::getById($eTrial['id']);
		$eTrialUpdated->build(['funders'], $posted([$eFunderA['id'] => 'Fondation', $eFunderB['id'] => 'Région Occitanie']));
		TrialLib::update($eTrialUpdated, ['funders']);

		$this->assertTrue($fw->ok(), 'échange, lu : '.json_encode($fw->get()));
		$this->assertEquals(['Fondation', 'Région Occitanie', 'Fondation terre', 'Région Occitanie !'], array_values(FunderLib::getByTrial($eTrial)->getColumn('name')));

		// Retirer un financeur et retaper son nom dans le même enregistrement : le retiré ne compte plus.
		$fw = new \FailWatch();

		$eTrialUpdated = TrialLib::getById($eTrial['id']);
		$eTrialUpdated->build(['funders'], ['funders' => [
			'id' => [$eFunderB['id'] => $eFunderB['id']],
			'name' => [$eFunderB['id'] => 'Région Occitanie'],
			'removed' => [$eFunderA['id']],
			'new' => 'fondation',
		]]);
		TrialLib::update($eTrialUpdated, ['funders']);

		$this->assertTrue($fw->ok(), 'retiré puis retapé, lu : '.json_encode($fw->get()));
		$this->assertEquals(['Région Occitanie', 'Fondation terre', 'Région Occitanie !', 'fondation'], array_values(FunderLib::getByTrial($eTrial)->getColumn('name')));
		$this->assertFalse(FunderLib::getByTrial($eTrial)->offsetExists($eFunderA['id']), 'le retiré part');

	}

	/**
	 * Un id posté deux fois, ou une liste qui n'en est pas une, est un appel forgé ; un id qui n'est pas un financeur
	 * de cet essai ne touche à rien, ni à l'essai qui le porte.
	 */
	public function testFundersForged(): void {

		$eTrial = $this->createTrial();
		$eTrialOther = $this->createTrial($this->ePlantZucchini);

		$eFunder = $this->createFunder($eTrial, 'A');
		$eFunderOther = $this->createFunder($eTrialOther, 'Autre');

		$fw = new \FailWatch();
		$cFunder = FunderLib::buildForTrial($eTrial, ['id' => [$eFunderOther['id'] => $eFunderOther['id']], 'name' => [$eFunderOther['id'] => 'Volé'], 'removed' => [$eFunderOther['id']]]);
		$this->assertTrue($fw->ok());
		$this->assertEquals([$eFunder['id']], $cFunder->getIds(), 'le financeur d\'un autre essai ne se construit pas');
		FunderLib::saveForTrial($eTrial, $cFunder);

		foreach([
			'un financeur posté deux fois' => ['id' => [0 => $eFunder['id'], 1 => $eFunder['id']], 'name' => [0 => 'A', 1 => 'A']],
			'une liste qui n\'en est pas une' => ['id' => 'x'],
		] as $case => $input) {

			$thrown = FALSE;

			try {
				FunderLib::buildForTrial($eTrial, $input);
			} catch(\NotExpectedAction) {
				$thrown = TRUE;
			}

			$this->assertTrue($thrown, $case.' est refusé');

		}

		$this->assertEquals('Autre', FunderLib::getByTrial($eTrialOther)->first()['name'], 'le financeur de l\'autre essai reste, ni renommé ni retiré');

	}

	/**
	 * Un essai public devient lisible à la clôture, et le reste rouvert (décidé le 2026-12-16). Cocher la case d'un
	 * essai déjà clos le publie à ce moment ; un essai non coché ne se publie jamais.
	 */
	public function testPublishedAt(): void {

		$this->setClock('2026-06-30 18:00:00');

		$eTrial = $this->createOpenTrial();
		$this->setPublic($eTrial, TRUE);

		$eTrial = TrialLib::getById($eTrial['id']);
		$this->assertEquals(NULL, $eTrial['publishedAt'], 'un essai en cours n\'est pas publié');
		$this->assertFalse($eTrial->acceptPublicRead());

		TrialLib::close($eTrial);

		$eTrial = TrialLib::getById($eTrial['id']);
		$this->assertEquals('2026-06-30 18:00:00', $eTrial['publishedAt'], 'la clôture publie');
		$this->assertTrue($eTrial->acceptPublicRead());

		$this->setClock('2026-07-02 09:00:00');

		TrialLib::reopen($eTrial);

		$eTrial = TrialLib::getById($eTrial['id']);
		$this->assertTrue($eTrial->isOpen());
		$this->assertEquals('2026-06-30 18:00:00', $eTrial['publishedAt'], 'la réouverture garde la publication');
		$this->assertTrue($eTrial->acceptPublicRead(), 'la page publique reste');

		$this->setPublic($eTrial, FALSE);
		$this->assertFalse(TrialLib::getById($eTrial['id'])->acceptPublicRead(), 'décocher retire la page');

		// Un essai clos sans la case, puis coché.
		$eTrialLate = $this->createOpenTrial();
		TrialLib::close($eTrialLate);
		$this->assertEquals(NULL, TrialLib::getById($eTrialLate['id'])['publishedAt'], 'un essai non coché ne se publie pas');

		$this->setClock('2026-07-03 10:00:00');
		$this->setPublic(TrialLib::getById($eTrialLate['id']), TRUE);
		$this->assertEquals('2026-07-03 10:00:00', TrialLib::getById($eTrialLate['id'])['publishedAt'], 'cocher un essai clos le publie');

	}

	/**
	 * La page du groupe liste ses essais publiés, et seulement les siens ; un groupe qui éteint les essais n'en
	 * montre plus aucun.
	 */
	public function testPublicByCommunity(): void {

		$this->setClock('2026-06-30 18:00:00');

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasQuotation', FALSE);

		$this->assertFalse(\structure\CommunityLib::hasPublicPage(\structure\StructureLib::getById($this->eStructureA['id'])), 'le cas : rien n\'ouvre la page du groupe');

		$eTrialPublic = $this->createOpenTrial();
		$this->setPublic($eTrialPublic, TRUE);
		TrialLib::close(TrialLib::getById($eTrialPublic['id']));

		$this->assertTrue(\structure\CommunityLib::hasPublicPage(\structure\StructureLib::getById($this->eStructureA['id'])), 'un essai publié suffit au lien des réglages');

		$eTrialPrivate = $this->createOpenTrial();
		TrialLib::close(TrialLib::getById($eTrialPrivate['id']));

		$eTrialOpen = $this->createOpenTrial();
		$this->setPublic($eTrialOpen, TRUE);

		$ids = TrialLib::getPublicByCommunity($this->eStructureA)->getIds();

		$this->assertTrue(in_array($eTrialPublic['id'], $ids), 'l\'essai publié est listé');
		$this->assertFalse(in_array($eTrialPrivate['id'], $ids), 'l\'essai non coché ne l\'est pas');
		$this->assertFalse(in_array($eTrialOpen['id'], $ids), 'l\'essai en cours ne l\'est pas');
		$this->assertFalse(in_array($eTrialPublic['id'], TrialLib::getPublicByCommunity($this->eStructureB)->getIds()), 'un autre groupe ne le liste pas');

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', FALSE);

		$eStructure = \structure\StructureLib::getById($this->eStructureA['id']);
		$this->assertEquals(0, TrialLib::getPublicByCommunity($eStructure)->count(), 'les essais éteints ne se montrent plus');
		$this->assertFalse(TrialLib::getById($eTrialPublic['id'])->acceptPublicRead(), 'ni leur page');

	}

	/**
	 * La page publique d'un essai publié se ferme avec son groupe : un groupe fermé ne publie plus rien.
	 */
	public function testPublicPageClosedCommunity(): void {

		$this->setClock('2026-06-30 18:00:00');

		$eTrial = $this->createOpenTrial();
		$this->setPublic($eTrial, TRUE);
		TrialLib::close(TrialLib::getById($eTrial['id']));

		$path = 'reseau/'.\structure\CommunityLib::getByStructure($this->eStructureA)['fqn'].'/essais/'.$eTrial['id'];

		$this->setUser(new \user\User());

		$this->assertEquals(NULL, $this->getViewPath($this->runGet($path)), 'le groupe actif montre l\'essai publié');

		// Le statut que `StructureLib::close()` pose, sans ses observateurs, que le test ne juge pas.
		\structure\Structure::model()->update($this->eStructureA, ['status' => \structure\Structure::CLOSED]);

		$this->assertEquals('/error:404', $this->getViewPath($this->runGet($path)), 'le groupe fermé rend la 404');

	}

	/** La vue que la page lève, `FALSE` pour toute autre action. */
	private function getViewPath(\Throwable $result): string|null|false {

		if($result instanceof \ViewAction === FALSE) {
			return FALSE;
		}

		return new \ReflectionProperty(\ViewAction::class, 'path')->getValue($result);

	}

	/** La vraie page en GET, ce qu'elle lève. Forme de `PhotoTest::runGet()`. */
	private function runGet(string $path): \Throwable {

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, 'GET');

		try {
			\Page::execute(\Route::getCompatiblePages($path), new \stdClass());
		} catch(\Throwable $e) {
			return $e;
		} finally {
			$method->setValue(NULL, $methodBefore);
		}

		return new \LogicException('l\'adresse '.$path.' n\'a rien levé');

	}

	private function assertPresentationProperties(bool $expected, array $properties, string $case, array $names = ['presentation', 'public', 'funders']): void {

		foreach($names as $name) {
			$this->assertEquals($expected, in_array($name, $properties, TRUE), $case.' : '.$name);
		}

	}

	private function addStaff(\user\User $eUser): void {

		// Comme le décor : une adhésion se pose comme l'acceptation d'une invitation l'écrit, sans build().
		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUser,
			'structure' => $this->eStructureA,
			'role' => \structure\RoleLib::getOne($this->eStructureA, 'admin'),
			'status' => \structure\Member::IN,
		]));

	}

	private function createFunder(Trial $eTrial, string $name, bool $asAuthor = FALSE): Funder {

		if($asAuthor) {
			$this->setUser($this->eUserStaff);
		}

		$fw = new \FailWatch();

		$eFunder = new Funder(['trial' => TrialLib::getById($eTrial['id'])]);
		$eFunder->build(FunderLib::getPropertiesCreate(), ['name' => $name]);
		FunderLib::create($eFunder);

		$this->assertTrue($fw->ok(), 'financeur '.$name.' ajouté, lu : '.json_encode($fw->get()));

		return $eFunder;

	}

	/** Une action postée comme le formulaire la poste, sur la forme de `dashboard\PreferenceTest::runPage()`. */
	private function runPage(string $page, array $post): \Throwable {

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, 'POST');

		$getPages = new \ReflectionMethod(\Page::class, 'getPages');

		$_POST = $post;
		$_REQUEST = $_POST;

		try {
			\Page::execute($getPages->invoke(NULL, $page), new \stdClass());
		} catch(\Throwable $e) {
			return $e;
		} finally {
			$_POST = [];
			$_REQUEST = [];
			$method->setValue(NULL, $methodBefore);
		}

		return new \LogicException('l\'action '.$page.' n\'a rien levé');

	}

	private function setPublic(Trial $eTrial, bool $public): void {

		$fw = new \FailWatch();

		$eTrial = TrialLib::getById($eTrial['id']);
		$eTrial->build(['public'], ['public' => (int)$public]);
		TrialLib::update($eTrial, ['public']);

		$this->assertTrue($fw->ok(), 'lu : '.json_encode($fw->get()));

	}

	private function getInput(\Collection $cFunder, array $input = []): array {

		return $input + [
			'id' => array_combine($cFunder->getIds(), $cFunder->getIds()),
			'name' => array_combine($cFunder->getIds(), $cFunder->getColumn('name')),
		];

	}

}
?>
