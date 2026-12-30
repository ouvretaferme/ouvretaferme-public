<?php
namespace trial;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La tuile des essais du tableau de bord d'un groupe : ceux en cours, et où en sont leurs saisies. L'équipe la lit, dans
 * un réseau comme dans un groupe de formation ; un producteur et un encadrant de formations ne la reçoivent pas. Joué par la
 * route du tableau de bord.
 *
 * Lancement : dev/test package=trial file=Dashboard
 */
class DashboardTest extends ResultsDecorTest {

	use \structure\PageReplayFixture;

	/** La dernière page ouverte, que `readRows()` rend. */
	private \ViewAction $action;

	public function setUp(): void {

		parent::setUp();

		// Pendant la mise en route d'un réseau, son parcours tient l'écran à la place du tableau de bord.
		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasStart', FALSE);

	}

	/** Ce que la page a préparé pour `$eUser`. */
	private function open(\structure\Structure $eStructure, \user\User $eUser): \stdClass {

		$data = new \stdClass();
		$action = $this->replayPage(ltrim(\structure\StructureUi::urlCommunity($eStructure), '/'), NULL, 'GET', $eUser, [], data: $data);

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception('Le tableau de bord ne s\'ouvre pas, lu : '.$this->describeThrown($action));
		}

		$this->action = $action;
		$this->setUser($eUser);

		return $data;

	}

	/** Les essais du test parmi ceux que la page a lus, dans son ordre : le groupe du décor peut avoir les siens. */
	private function getSeeded(\stdClass $data, array $ids): array {
		return array_values(array_intersect($data->cTrialOpen->getIds(), $ids));
	}

	private function rename(Trial $eTrial, string $name, ?string $deadline = NULL): Trial {

		$fw = new \FailWatch();

		$eTrial->build(['name', 'reminder', 'deadline'], ['name' => $name, 'reminder' => 0, 'deadline' => (string)$deadline]);
		TrialLib::update($eTrial, ['name', 'deadline']);

		$this->assertTrue($fw->ok(), $name.' réglé, lu : '.json_encode($fw->get()));

		return $eTrial;

	}

	/** Les lignes d'essai que la dernière page ouverte affiche, chacune par son adresse : son texte et sa barre. */
	private function readRows(): array {

		$callback = new \ReflectionProperty(\View::class, 'callback')->getValue($this->getView('structure/community', '/groupe/{id}'));

		// La vue type son gabarit par une interface, que `renderReplayed()` ne sait pas instancier : `CommunityAction` le
		// choisit, et complète les données que la page n'a pas préparées.
		$view = new class(NULL, $callback) extends \View {

			public string $html = '';

			public function getContentType(): string {
				return 'text/html';
			}

			public function render(\stdClass $data, ?\Template $template = NULL): void {

				$template->setData($data);
				ob_start();

				try {
					$this->callback->call($this, $data, $template);
				} finally {
					$this->html = ob_get_clean();
				}

			}

		};

		$this->action->render($view);

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$view->html.'</body></html>', LIBXML_NOERROR);

		$rows = [];

		foreach($document->querySelectorAll('.util-share-row:has(a[href*="/essais/"])') as $row) {
			$rows[$row->querySelector('a')->getAttribute('href')] = [
				'text' => $row->textContent,
				'bar' => $row->querySelector('.util-progress') !== NULL,
			];
		}

		return $rows;

	}

	/** Seuls les essais en cours du groupe s'y lisent : ni celui en préparation, ni le clôturé, ni celui d'un autre groupe. */
	public function testOnlyOpenTrialsOfTheCommunity(): void {

		$trials = $this->open($this->eStructureA, $this->eUserStaff)->trials;

		$eTrialOpen = $this->openTrial(1);
		$eTrialClosed = $this->openTrial(1);
		$this->close($eTrialClosed);
		$eTrialDraft = $this->createTrial();

		$eTrialOther = $this->openTrial(1);

		// Écrit sans build() : un essai ne change pas de groupe à l'écran, et le cas veut un essai en cours ailleurs.
		Trial::model()->update($eTrialOther, ['community' => $this->eStructureB]);

		$data = $this->open($this->eStructureA, $this->eUserStaff);

		$this->assertEquals([$eTrialOpen['id']], $this->getSeeded($data, [$eTrialOpen['id'], $eTrialClosed['id'], $eTrialDraft['id'], $eTrialOther['id']]), 'le groupe lit son essai en cours');
		$this->assertEquals($trials + 1, $data->trials, 'et ne compte que lui');

		$this->assertEquals([$eTrialOther['id']], $this->getSeeded($this->open($this->eStructureB, $this->eUserOther), [$eTrialOpen['id'], $eTrialOther['id']]), 'l\'autre groupe lit le sien');

	}

	/** Deux saisies terminées, une en cours et un refus se lisent 2 sur 3. */
	public function testDeclinedIsOutOfTheTotal(): void {

		$eTrial = $this->rename($this->openTrial(3), 'Radis <b>');

		$this->assertTrue($this->invite($eTrial, [$this->users[3]])->ok(), 'quatrième ferme invitée');
		ParticipantLib::decline($this->getParticipant($eTrial, $this->users[3]));

		foreach([0, 1] as $position) {
			ParticipantLib::finish($this->getParticipant($eTrial, $this->users[$position]));
		}

		$data = $this->open($this->eStructureA, $this->eUserStaff);
		$eTrialRead = $data->cTrialOpen[$eTrial['id']];

		$this->assertEquals([2, 3], [$eTrialRead['participantsFinished'], $eTrialRead['participants']], 'les saisies terminées et les fermes qui participent');

		$row = $this->readRows()[TrialUi::url($eTrial)];

		$this->assertTrue(str_contains($row['text'], s("{value} sur {total}", ['value' => 2, 'total' => 3])) and $row['bar'], 'la ligne le dit et le dessine, lu : '.$row['text']);
		$this->assertTrue(str_contains($row['text'], 'Radis <b>'), 'le nom de l\'essai est échappé');

	}

	/** Une ferme qui n'a rien rendu laisse une barre vide ; un essai que toutes ont refusé n'en a pas. */
	public function testEmptyTrialHasNoBar(): void {

		$eTrialWaiting = $this->openTrial(1);

		$eTrialRefused = $this->createTrial();
		$this->createVariety($eTrialRefused, 'Variété A');
		$this->assertTrue($this->invite($eTrialRefused, [$this->users[1]])->ok(), 'ferme invitée');
		TrialLib::start(TrialLib::getById($eTrialRefused['id']));
		ParticipantLib::decline($this->getParticipant($eTrialRefused, $this->users[1]));

		$this->open($this->eStructureA, $this->eUserStaff);
		$rows = $this->readRows();

		$row = $rows[TrialUi::url($eTrialWaiting)];
		$this->assertTrue(str_contains($row['text'], s("{value} sur {total}", ['value' => 0, 'total' => 1])) and $row['bar'], 'aucune saisie terminée, lu : '.$row['text']);

		$row = $rows[TrialUi::url($eTrialRefused)];
		$this->assertEquals([TRUE, FALSE], [str_contains($row['text'], s("Aucun participant")), $row['bar']], 'toutes ont refusé, lu : '.$row['text']);

	}

	/** La date limite la plus proche d'abord, puis les essais sans date limite par leur nom ; cinq au plus, que le chiffre dépasse. */
	public function testOrderAndMax(): void {

		$this->setClock('2026-06-01 10:00:00');

		// Les essais que le groupe du décor aurait déjà se rangeraient parmi ceux du cas.
		foreach(TrialLib::getOpenByCommunity($this->eStructureA) as $eTrial) {
			$this->close($eTrial);
		}

		$ids = [];

		foreach([
			'Persil' => NULL,
			'Endive' => '2026-09-30',
			'Batavia' => NULL,
			'Zinnia' => '2026-07-15',
			'Aneth' => '2026-09-30',
			'Radis' => NULL,
		] as $name => $deadline) {
			$ids[$name] = $this->rename($this->openTrial(1), $name, $deadline)['id'];
		}

		$data = $this->open($this->eStructureA, $this->eUserStaff);

		$this->assertEquals(
			[$ids['Zinnia'], $ids['Aneth'], $ids['Endive'], $ids['Batavia'], $ids['Persil']],
			$data->cTrialOpen->getIds(),
			'les cinq premiers, dans l\'ordre'
		);
		$this->assertEquals(6, $data->trials, 'le chiffre compte les six');

	}

	/** Toute l'équipe la lit, conseiller compris. L'encadrant de formations et le producteur du même réseau n'en reçoivent rien. */
	public function testReaders(): void {

		$eTrial = $this->openTrial(1);

		// Un rôle se pose comme dans `TrialDecorTest`, sans build().
		foreach(['advisor' => $this->eUserOutside, 'supervisor' => $this->eUserOther] as $role => $eUser) {
			\structure\MemberLib::create(new \structure\Member([
				'user' => $eUser,
				'structure' => $this->eStructureA,
				'role' => \structure\RoleLib::getOne($this->eStructureA, $role),
				'status' => \structure\Member::IN,
			]));
		}

		foreach([
			'l\'administrateur' => [$this->eUserStaff, TRUE],
			'le conseiller' => [$this->eUserOutside, TRUE],
			'l\'encadrant de formations' => [$this->eUserOther, FALSE],
			'le producteur' => [$this->eUserMember, FALSE],
		] as $reader => [$eUser, $expected]) {

			$data = $this->open($this->eStructureA, $eUser);

			$this->assertEquals($expected ? [$eTrial['id']] : [], $this->getSeeded($data, [$eTrial['id']]), $reader);
			$this->assertEquals($expected, $data->trials > 0, $reader.', le chiffre');

		}

	}

	/** Un groupe de formation qui mène des essais les lit aussi, et un groupe qui les éteint n'en lit plus. */
	public function testEducationAndFeature(): void {

		$eStructureEducation = \structure\StructureLib::getById(\structure\FixtureLib::G2);

		$this->assertDecorPresent($eStructureEducation->notEmpty(), 'le groupe de formation G2 du décor');

		\structure\MemberLib::create(new \structure\Member([
			'user' => $this->eUserStaff,
			'structure' => $eStructureEducation,
			'role' => \structure\RoleLib::getOne($eStructureEducation, 'admin'),
			'status' => \structure\Member::IN,
		]));

		$eTrial = $this->openTrial(1);

		// Écrit sans build() : un essai ne change pas de groupe à l'écran, et le cas veut celui d'un groupe de formation.
		Trial::model()->update($eTrial, ['community' => $eStructureEducation]);

		foreach([TRUE, FALSE] as $on) {

			\structure\FeatureLib::updateFeature($eStructureEducation, 'hasCommunityTrial', $on);

			$data = $this->open(\structure\StructureLib::getById($eStructureEducation['id']), $this->eUserStaff);

			$this->assertEquals($on ? [$eTrial['id']] : [], $this->getSeeded($data, [$eTrial['id']]), $on ? 'allumée' : 'éteinte');

		}

	}

}
?>
