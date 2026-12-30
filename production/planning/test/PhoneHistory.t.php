<?php
namespace planning;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * L'historique d'une intervention au téléphone et au bureau : chaque geste y dit ce qui a été fait, combien, quand et par
 * qui, et le nom d'une personne y est échappé.
 *
 * Les événements sont ceux que la page prépare (`planning/taskDetail:history`), écrits par le produit. Un cas ne lit que ce
 * que la largeur montre (`PhoneFixture`) ; le rendu à 360 px se juge dans Chrome.
 *
 * L'horloge est au jeudi de la semaine 39 (`HarvestFixtureTest`), et chaque geste a son heure.
 *
 * Lancement : dev/test package=planning file=PhoneHistory
 */
class PhoneHistoryTest extends HarvestFixtureTest {

	use \main\PhoneFixture;

	/**
	 * Le téléphone lit les mêmes valeurs que le bureau. Il sépare par un point la date de la personne, et ne montre pas le
	 * tiret d'un geste sans personne.
	 */
	public function testEachEventSaysWhatHowMuchWhenAndWho(): void {

		$html = $this->getHistoryHtml($eUserWorker);

		if($html === NULL) {
			return;
		}

		$member = $this->getFullName($this->getMember());
		$worker = $this->getFullName($eUserWorker);
		$date = date('d/m/Y', strtotime(\Clock::date()));
		$day = date('d/m', strtotime(\Clock::date()));

		$this->assertEquals([
			[$date.' à 10:50 ·', 'Commentaire', $member],
			[$date.' à 10:40', 'Marquée comme faite'],
			[$date.' à 10:30 ·', 'Récolte du '.$day, '-2,5 kg', $member],
			[$date.' à 10:20 ·', 'Temps de travail du '.$day.' pour '.$worker, '+1h15', $member],
			[$date.' à 10:10 ·', 'Récolte du '.$day, '+1 012 kg', $member],
			[$date.' à 10:00 ·', 'Création de l\'intervention', $member],
		], $this->getRows($this->getPhoneDocument($html)), 'au téléphone, le geste sans personne finit sur sa date');

		$this->assertEquals([
			[$date.' à 10:50', 'Commentaire', '', $member],
			[$date.' à 10:40', 'Marquée comme faite', '', '-'],
			[$date.' à 10:30', 'Récolte du '.$day, '-2,5 kg', $member],
			[$date.' à 10:20', 'Temps de travail du '.$day.' pour '.$worker, '+1h15', $member],
			[$date.' à 10:10', 'Récolte du '.$day, '+1 012 kg', $member],
			[$date.' à 10:00', 'Création de l\'intervention', '', $member],
		], $this->getRows($this->getDesktopDocument($html), withEmpty: TRUE), 'au bureau, une colonne par valeur');

	}

	/** Le nom de la personne se lit deux fois dans un temps, dans l'événement et au bout du rang. */
	public function testANameIsEscaped(): void {

		$eUser = new \user\User(['id' => 1, 'firstName' => 'zz <b>Léa</b>', 'lastName' => 'O\'Brien & fils']);

		$html = new TaskDetailUi()->getHistory(new \series\Task(), [[
			'date' => \Clock::date().' 10:00:00',
			'event' => \series\History::TIME,
			'user' => $eUser,
			'element' => new \series\History(['worker' => $eUser, 'day' => \Clock::date(), 'time' => 1.0])
		]]);

		$row = $this->getRows($this->getPhoneDocument($html))[0];

		$this->assertEquals('zz <b>Léa</b> O\'Brien & fils', $row[3]);
		$this->assertTrue(str_ends_with($row[1], ' pour zz <b>Léa</b> O\'Brien & fils'), 'l\'événement ne nomme pas la personne telle qu\'elle est écrite : '.$row[1]);

	}

	/**
	 * L'historique d'une récolte, un geste toutes les dix minutes : une quantité ajoutée, un temps, une quantité retirée, un
	 * geste sans personne et un commentaire. `$eUserWorker` reçoit la personne dont le temps est noté, une autre que celle
	 * qui le note. NULL quand le décor manque.
	 */
	private function getHistoryHtml(?\user\User &$eUserWorker): ?string {

		$eUserWorker = \structure\MemberLib::getUsersByStructure($this->eStructure)
			->find(fn(\user\User $eUser) => $eUser->is($this->getMember()) === FALSE, limit: 1, default: new \user\User());

		if($this->assertDecorPresent($eUserWorker->notEmpty() and $this->eStructure->hasTime(), 'un second membre sur la structure '.static::STRUCTURE.', qui suit le temps de travail') === FALSE) {
			return NULL;
		}

		$eTask = $this->createTaskHarvest(week: \Clock::week(), date: \Clock::date());

		$this->setClock(\Clock::date().' 10:10:00');
		$this->createHarvest($eTask, 1012.0);

		$this->setClock(\Clock::date().' 10:20:00');

		// Sans `build()`, qui vérifierait le jour et le temps saisis : le décor pose les siens
		\series\TimesheetLib::create(new \series\Timesheet([
			'structure' => $this->eStructure,
			'user' => $eUserWorker,
			'series' => $eTask['series'],
			'cultivation' => $eTask['cultivation'],
			'plant' => $eTask['plant'],
			'task' => $eTask,
			'time' => 1.25,
			'date' => \Clock::date(),
			'week' => \Clock::week(),
		]));

		$this->setClock(\Clock::date().' 10:30:00');
		$this->createHarvest($eTask, -2.5);

		// Un geste sans personne, que le schéma admet (`History.user`)
		$this->setClock(\Clock::date().' 10:40:00');
		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(new \user\User());
		\series\HistoryLib::createForTask($eTask, \series\History::DONE);
		\user\ConnectionLib::setOnline($eUserOnline);

		$this->createComment($eTask, 'Commentaire du décor', '10:50:00');

		$action = $this->executePage('planning/taskDetail:history', ['id' => $this->eStructure['id'], 'task' => $eTask['id']], 'GET');

		if($this->assertTrue($action instanceof \ViewAction, 'le panneau de l\'historique ne se rend pas') === FALSE) {
			return NULL;
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		return new TaskDetailUi()->getHistory($data->eTask, $data->history);

	}

	private function getFullName(\user\User $eUser): string {
		return trim($eUser['firstName'].' '.$eUser['lastName']);
	}

	/** Les valeurs de chaque rang, dans l'ordre des colonnes, avec ou sans les cellules vides, que la carte ne montre pas. */
	private function getRows(\Dom\HTMLDocument $document, bool $withEmpty = FALSE): array {

		return array_map(
			fn(\Dom\Element $row) => array_values(array_filter(array_map($this->getPhoneText(...), iterator_to_array($row->children)), fn(string $text) => $withEmpty or $text !== '')),
			iterator_to_array($document->querySelectorAll('tbody > tr'))
		);

	}

}
?>
