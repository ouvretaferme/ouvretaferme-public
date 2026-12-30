<?php
namespace journal;

/**
 * La case « Journal de bilan ? » du panneau de création d'un journal personnalisé, par la route
 * `journalCode:doCreate` exécutée pour de vrai (\Page::execute).
 *
 * Défaut gardé : le panneau affichait la case, mais la liste de construction de la création ne la portait
 * pas. La valeur postée était écartée sans erreur, et le journal naissait hors des journaux de bilan
 * (JournalCodeLib::getForBilan()), ses écritures restant dans les lectures qui les écartent.
 *
 * Le décor : F5, plan agricole. Les journaux de test y sont créés dans la transaction.
 *
 * Lancement : dev/test package=journal file=JournalCodeCreateBilan
 */
class JournalCodeCreateBilanTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	public function testCheckedBoxCreatesBilanJournal(): void {

		$code = $this->getUnusedCode();

		$this->assertEquals(\ReloadAction::class, $this->create($code, ['isBilan' => '1']), 'la création passe');

		$eJournalCode = $this->readByCode($code);

		$this->assertTrue($eJournalCode['isBilan'], 'le journal coché naît journal de bilan');
		$this->assertTrue($eJournalCode['isCustom'], 'le journal créé est personnalisé');

		JournalCodeLib::clearCache();
		$this->assertTrue(JournalCodeLib::getForBilan()->offsetExists($eJournalCode['id']), 'les lectures des journaux de bilan le comptent');

	}

	public function testUncheckedBoxCreatesOrdinaryJournal(): void {

		$code = $this->getUnusedCode();

		// Le navigateur ne poste pas une case décochée
		$this->assertEquals(\ReloadAction::class, $this->create($code, []), 'la création passe');

		$this->assertFalse($this->readByCode($code)['isBilan'], 'le journal non coché reste hors des journaux de bilan');

	}

	public function testApiListIsUnchanged(): void {

		$this->assertFalse(in_array('isBilan', JournalCodeLib::getPropertiesCreate('api'), TRUE), 'l\'API n\'exige pas isBilan de ses clients');

	}

	private function getUnusedCode(): string {

		foreach(range(0, 99) as $index) {

			$code = 'ZB'.str_pad((string)$index, 2, '0', STR_PAD_LEFT);

			if(JournalCode::model()->whereCode($code)->exists() === FALSE) {
				return $code;
			}

		}

		throw new \Exception('Aucun code de journal libre pour le test');

	}

	private function readByCode(string $code): JournalCode {

		return JournalCode::model()
			->select(['id', 'isBilan', 'isCustom'])
			->whereCode($code)
			->get();

	}

	/**
	 * La route telle que le panneau la poste, sous l'administrateur de F5. Rend la classe de l'action levée,
	 * suivie du nom du refus pour un `FailAction`, ou la classe d'une exception qui n'est pas une action, pour
	 * faire échouer l'assertion au lieu d'interrompre le fichier.
	 */
	private function create(string $code, array $input): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail('decor.f5.admin@example.org')->get());

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		$input += [
			'code' => $code,
			'name' => 'Journal de bilan du test',
			'isDisplayed' => '1',
		];
		$request = $input + ['structure' => (string)static::STRUCTURE];

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $input, $request];

		try {
			\Page::execute([['journal/journalCode', '/@/journal/journalCode:doCreate', [], NULL]], new \stdClass());
			return 'aucune action';
		} catch(\FailAction $action) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);
			return \FailAction::class.' '.(is_string($fail) ? $fail : $fail->getLast());
		} catch(\Action $action) {
			return get_class($action);
		} catch(\Throwable $exception) {
			return get_class($exception).' '.$exception->getMessage();
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

}
?>
