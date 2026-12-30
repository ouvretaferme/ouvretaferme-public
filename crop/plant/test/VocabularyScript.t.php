<?php
namespace plant;

/**
 * Le script `migration/2026-12-27-varietes-vocabulaire.php` : trois mots entrent au vocabulaire, le melon et la courge
 * en acceptent de nouveaux, la laitue en perd deux.
 *
 * Une base de dev où il est déjà joué ne porte plus l'état qu'il trouve : chaque cas retire les trois mots et repose les
 * listes des espèces, dans une transaction que `tearDown()` annule.
 *
 * Lancement : dev/test package=plant file=VocabularyScript
 */
class VocabularyScriptTest extends \dev\TransactionTest {

	const array WORDS = ['charentais' => 'Charentais', 'galia' => 'Galia', 'spaghetti' => 'Spaghetti'];

	/** Les mots que chaque espèce accepte avant le script, dans leur ordre. */
	const array ACCEPTED = [
		'melon' => ['f1'],
		'courge' => ['f1', 'potimarron', 'butternut', 'vert'],
		'laitue' => ['verte', 'batavia', 'plein-champ', 'rouge', 'sous-abri', 'blonde'],
		'tomate' => ['f1', 'plein-champ', 'jaune'],
	];

	protected function getTransactionModel(): \ModuleModel {
		return new \reference\PlantTagModel();
	}

	public function testPlaysOnce(): void {

		$this->setBefore();

		$script = $this->getScript();

		$this->assertFalse($script->check(), 'sans les trois mots, le script est à jouer');
		$this->assertEquals('', $this->run($script), 'aucune espèce ni aucun mot ne manque');
		$this->assertTrue($script->check(), 'joué, il se dit joué');

		$cPlantTag = \reference\PlantTag::model()
			->select(['fqn', 'name', 'usage'])
			->whereFqn('IN', array_keys(self::WORDS))
			->sort(['fqn' => SORT_ASC])
			->getCollection();

		$this->assertEquals(self::WORDS, $cPlantTag->getColumn('name', 'fqn'), 'chaque mot porte son nom');
		$this->assertEquals([\reference\PlantTag::VEGETABLE], array_values(array_unique($cPlantTag->getColumn('usage'))));

		$expected = [
			'melon' => ['f1', 'charentais', 'galia', 'jaune', 'vert'],
			'courge' => ['f1', 'potimarron', 'butternut', 'vert', 'spaghetti'],
			'laitue' => ['verte', 'batavia', 'rouge', 'blonde'],
			'tomate' => ['f1', 'plein-champ', 'jaune'],
		];

		$this->assertEquals($expected, $this->readAccepted(), 'les listes gagnent et perdent leurs mots sans changer d\'ordre');
		$this->assertEquals(2, \reference\PlantTag::model()->whereFqn('IN', ['plein-champ', 'sous-abri'])->count(), 'les mots que perd la laitue restent au vocabulaire');

		$this->run($script);

		$this->assertEquals($expected, $this->readAccepted(), 'un second passage ne change rien');
		$this->assertEquals(3, \reference\PlantTag::model()->whereFqn('IN', array_keys(self::WORDS))->count());

	}

	public function testALaterChoiceIsNotUndone(): void {

		$this->setBefore();

		$script = $this->getScript();
		$this->run($script);

		$this->setAccepted('melon', ['f1', 'charentais']);
		$this->setAccepted('laitue', ['batavia', 'plein-champ']);

		$this->assertTrue($script->check(), 'une liste changée ensuite ne le fait pas rejouer');

	}

	public function testWhatIsAlreadyThereIsNotDoubled(): void {

		$this->setBefore();

		$ePlantTag = new \reference\PlantTag([
			'fqn' => 'galia',
			'name' => 'Galia',
			'usage' => \reference\PlantTag::VEGETABLE,
		]);

		\reference\PlantTag::model()->insert($ePlantTag);

		$this->setAccepted('melon', ['jaune', 'f1', 'galia']);

		$script = $this->getScript();

		$this->assertFalse($script->check(), 'un mot sur trois ne suffit pas');

		$this->run($script);

		$this->assertTrue($script->check());
		$this->assertEquals(['jaune', 'f1', 'galia', 'charentais', 'vert'], $this->readAccepted()['melon']);

	}

	public function testAnAbsentSpeciesIsNamed(): void {

		$this->setBefore();

		\reference\Plant::model()
			->whereFqn('melon')
			->update(['fqn' => 'melon-parti-du-decor']);

		$this->assertEquals("espèce absente : melon\n", $this->run($this->getScript()));

		$accepted = $this->readAccepted();

		$this->assertEquals(['f1', 'potimarron', 'butternut', 'vert', 'spaghetti'], $accepted['courge'], 'les autres espèces reçoivent leurs mots');
		$this->assertEquals(['verte', 'batavia', 'rouge', 'blonde'], $accepted['laitue']);

	}

	public function testAnAbsentWordIsNamed(): void {

		$this->setBefore();

		\reference\PlantTag::model()
			->whereFqn('jaune')
			->update(['fqn' => 'jaune-parti-du-decor']);

		$this->assertEquals("mots absents : jaune\n", $this->run($this->getScript()));
		$this->assertEquals(['f1', 'charentais', 'galia', 'vert'], $this->readAccepted()['melon'], 'les autres mots s\'ajoutent');

	}

	/**
	 * La liste de la laitue, traitée la dernière, ne se lit pas : ni les mots ni les listes déjà écrits ne restent. Un mot
	 * resté seul ferait dire au script qu'il est joué.
	 */
	public function testAFailureLeavesNothing(): void {

		$this->setBefore();

		\reference\Plant::model()
			->whereFqn('laitue')
			->update(['tagsAccepted' => new \Sql('\'"illisible"\'')]);

		$script = $this->getScript();
		$stopped = FALSE;

		try {
			$this->run($script);
		} catch(\TypeError) {
			$stopped = TRUE;
		}

		$this->assertTrue($stopped, 'une liste illisible arrête le script');
		$this->assertFalse($script->check(), 'aucun mot ne reste, le script est encore à jouer');
		$this->assertEquals(self::ACCEPTED['melon'], $this->readAccepted(['melon'])['melon'], 'la liste du melon, écrite avant l\'arrêt, est revenue');

	}

	/* ------------------------------------------------------------------ le décor de ce fichier */

	private function getScript(): \data\UpgradeLib {
		return require LIME_DIRECTORY.'/migration/2026-12-27-varietes-vocabulaire.php';
	}

	/** Joue le script et rend ce qu'il écrit à l'écran. */
	private function run(\data\UpgradeLib $script): string {

		ob_start();

		try {
			$script->run();
		} finally {
			$output = ob_get_clean();
		}

		return $output;

	}

	private function setBefore(): void {

		\reference\PlantTag::model()
			->whereFqn('IN', array_keys(self::WORDS))
			->delete();

		foreach(self::ACCEPTED as $plantFqn => $words) {
			$this->setAccepted($plantFqn, $words);
		}

		$this->assertEquals(self::ACCEPTED, $this->readAccepted(), 'le référentiel porte les quatre espèces et leurs mots');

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
	private function readAccepted(array $plantFqns = ['melon', 'courge', 'laitue', 'tomate']): array {

		$fqns = \reference\PlantTag::model()
			->select(['id', 'fqn'])
			->getCollection()
			->getColumn('fqn', 'id');

		$accepted = [];

		foreach($plantFqns as $plantFqn) {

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
