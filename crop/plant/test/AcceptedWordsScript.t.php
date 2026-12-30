<?php
namespace plant;

/**
 * Le script `migration/2026-12-29-varietes-mots-acceptes.php` : la tomate et l'aubergine acceptent « verte », la carotte
 * « ronde », la betterave « longue », le radis botte « blanc », le concombre « jaune » et « blanc ».
 *
 * Une base de dev où il est déjà joué ne porte plus l'état qu'il trouve : chaque cas repose les listes des espèces, dans une
 * transaction que `tearDown()` annule.
 *
 * Lancement : dev/test package=plant file=AcceptedWordsScript
 */
class AcceptedWordsScriptTest extends \dev\TransactionTest {

	/** Les mots que chaque espèce accepte avant le script, dans leur ordre. Le poivron n'est pas du script. */
	const array BEFORE = [
		'tomate' => ['f1', 'cerise', 'jaune'],
		'aubergine' => ['f1', 'violette'],
		'carotte' => ['f1', 'longue'],
		'betterave' => ['f1', 'rouge'],
		'radis-botte' => ['f1', 'rond'],
		'concombre' => ['lisse', 'f1'],
		'poivron' => ['f1', 'vert'],
	];

	const array AFTER = [
		'tomate' => ['f1', 'cerise', 'jaune', 'verte'],
		'aubergine' => ['f1', 'violette', 'verte'],
		'carotte' => ['f1', 'longue', 'ronde'],
		'betterave' => ['f1', 'rouge', 'longue'],
		'radis-botte' => ['f1', 'rond', 'blanc'],
		'concombre' => ['lisse', 'f1', 'jaune', 'blanc'],
		'poivron' => ['f1', 'vert'],
	];

	protected function getTransactionModel(): \ModuleModel {
		return new \reference\PlantModel();
	}

	public function testPlaysOnce(): void {

		$this->setBefore();

		$script = $this->getScript();

		$this->assertFalse($script->check(), 'sans aucun des sept mots, le script est à jouer');

		$script->run();

		$this->assertTrue($script->check(), 'joué, il se dit joué');
		$this->assertEquals(self::AFTER, $this->readAccepted(), 'chaque espèce gagne ses mots à la suite, le poivron ne change pas');

		$script->run();

		$this->assertEquals(self::AFTER, $this->readAccepted(), 'un second passage ne change rien');

	}

	public function testAWordRemovedLaterStaysRemoved(): void {

		$this->setBefore();

		$script = $this->getScript();
		$script->run();

		$this->setAccepted('tomate', self::BEFORE['tomate']);
		$this->assertTrue($script->check(), 'un mot retiré ne le fait pas rejouer');

		foreach(['aubergine', 'carotte', 'betterave', 'radis-botte'] as $plantFqn) {
			$this->setAccepted($plantFqn, self::BEFORE[$plantFqn]);
		}

		$this->setAccepted('concombre', ['lisse', 'f1', 'blanc']);
		$this->assertTrue($script->check(), 'six mots retirés ne le font pas rejouer');

	}

	public function testAWordOfAnotherSpeciesDoesNotCount(): void {

		$this->setBefore();
		$this->setAccepted('poivron', ['f1', 'verte', 'blanc', 'jaune']);
		$this->setAccepted('tomate', ['f1', 'blanc', 'jaune']);

		$this->assertFalse($this->getScript()->check(), 'un mot accepté par une autre espèce que la sienne ne prouve rien');

	}

	public function testAWordAlreadyAcceptedIsNotDoubled(): void {

		$this->setBefore();
		$this->setAccepted('concombre', ['blanc', 'lisse']);

		$this->getScript()->run();

		$this->assertEquals(['blanc', 'lisse', 'jaune'], $this->readAccepted()['concombre']);

	}

	/**
	 * La liste du concombre, traité le dernier, ne se lit pas. Un mot resté seul ferait dire au script qu'il est joué.
	 */
	public function testAFailureLeavesNothing(): void {

		$this->setBefore();

		\reference\Plant::model()
			->whereFqn('concombre')
			->update(['tagsAccepted' => new \Sql('\'"illisible"\'')]);

		$script = $this->getScript();

		$this->assertStops($script, \Error::class);
		$this->assertFalse($script->check(), 'le script est encore à jouer');

		$plantFqns = array_keys(array_diff_key(self::BEFORE, ['concombre' => TRUE]));

		$this->assertEquals(array_intersect_key(self::BEFORE, array_flip($plantFqns)), $this->readAccepted($plantFqns), 'les listes écrites avant l\'arrêt sont revenues');

	}

	public function testAnAbsentSpeciesStops(): void {

		$this->setBefore();

		\reference\Plant::model()
			->whereFqn('concombre')
			->update(['fqn' => 'concombre-parti-du-decor']);

		$script = $this->getScript();

		$this->assertStops($script, \Exception::class, 'Espèce absente du référentiel : concombre');
		$this->assertFalse($script->check(), 'le script est encore à jouer');

		\reference\Plant::model()
			->whereFqn('concombre-parti-du-decor')
			->update(['fqn' => 'concombre']);

		$script->run();

		$this->assertEquals(self::AFTER, $this->readAccepted(), 'l\'espèce revenue, le script se joue');

	}

	public function testAnAbsentWordStops(): void {

		$this->setBefore();

		\reference\PlantTag::model()
			->whereFqn('blanc')
			->update(['fqn' => 'blanc-parti-du-decor']);

		$script = $this->getScript();

		$this->assertStops($script, \Exception::class, 'Mot absent du référentiel : blanc');
		$this->assertFalse($script->check(), 'le script est encore à jouer');

	}

	/* ------------------------------------------------------------------ le décor de ce fichier */

	private function getScript(): \data\UpgradeLib {
		return require LIME_DIRECTORY.'/migration/2026-12-29-varietes-mots-acceptes.php';
	}

	private function assertStops(\data\UpgradeLib $script, string $class, ?string $message = NULL): void {

		$stopped = NULL;

		try {
			$script->run();
		} catch(\Throwable $e) {
			$stopped = $e;
		}

		$this->assertTrue($stopped instanceof $class, 'le script s\'arrête');

		if($message !== NULL) {
			$this->assertEquals($message, $stopped?->getMessage());
		}

	}

	private function setBefore(): void {

		foreach(self::BEFORE as $plantFqn => $words) {
			$this->setAccepted($plantFqn, $words);
		}

		$this->assertEquals(self::BEFORE, $this->readAccepted(), 'le référentiel porte les sept espèces et leurs mots');

	}

	private function setAccepted(string $plantFqn, array $words): void {

		$ids = \reference\PlantTag::model()
			->select(['id', 'fqn'])
			->whereFqn('IN', $words)
			->getCollection()
			->getColumn('id', 'fqn');

		\reference\Plant::model()
			->whereFqn($plantFqn)
			->update(['tagsAccepted' => array_map(fn(string $word) => $ids[$word], $words)]);

	}

	/**
	 * Les mots que chaque espèce accepte, par leur code et dans leur ordre.
	 */
	private function readAccepted(?array $plantFqns = NULL): array {

		$fqns = \reference\PlantTag::model()
			->select(['id', 'fqn'])
			->getCollection()
			->getColumn('fqn', 'id');

		$accepted = [];

		foreach($plantFqns ?? array_keys(self::BEFORE) as $plantFqn) {

			$ePlant = \reference\Plant::model()
				->select(['id', 'tagsAccepted'])
				->whereFqn($plantFqn)
				->get();

			$accepted[$plantFqn] = $ePlant->empty() ? [] : array_map(fn(int $id) => $fqns[$id] ?? '?', $ePlant['tagsAccepted']);

		}

		return $accepted;

	}

}
?>
