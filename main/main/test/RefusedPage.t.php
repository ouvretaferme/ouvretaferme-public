<?php
namespace main;

/**
 * Un refus (`FailAction`) s'affiche en page quand la page a été ouverte par son adresse, rechargement d'un panneau compris.
 * Un geste ajax, un script, l'application et la ligne de commande gardent leur réponse.
 *
 * Lancement : dev/test package=main file=RefusedPage
 */
class RefusedPageTest extends \Test {

	private bool $uploadOpenInitial;

	public function setUp() {
		$this->uploadOpenInitial = MainSetting::$uploadOpen;
	}

	public function tearDown() {

		MainSetting::$uploadOpen = $this->uploadOpenInitial;
		$_FILES = [];

		\Route::resetRequestedWith();

		// La page rendue ouvre une session
		\session\SessionLib::reset();

	}

	public function testOneRefusalIsTheTitle() {

		$page = $this->open('http', ['quotation\Collect::closedAlready']);

		$this->assertEquals([$this->getMessage('quotation', 'Collect::closedAlready')], $page['titles'], 'la phrase du refus est le titre');
		$this->assertEquals(['Revenez à la page précédente pour continuer.'], $page['lines']);
		$this->assertFalse(str_contains($page['response'], 'closedAlready'), 'le nom technique du refus reste hors de la réponse');
		$this->assertTrue(str_starts_with(ltrim($page['response']), '<!DOCTYPE html>'), 'rien ne s\'imprime devant la page');

	}

	public function testTheStatusStaysTheSame() {

		header('HTTP/1.0 200 OK');

		$this->open('http', ['quotation\Collect::closedAlready']);

		$this->assertEquals(200, http_response_code());

	}

	public function testTheRefusalKeepsItsArguments() {

		new \ReflectionProperty(\Route::class, 'requestedWith')->setValue(NULL, 'http');

		$html = $this->capture(fn() => new \FailAction('pass\Pass::basketCancel.unverified', ['partner' => \payment\Link::STRIPE])->run());

		$this->assertTrue(str_contains($html, 'Le prestataire de paiement Stripe n\'a pas encore répondu.'), 'la phrase porte la valeur donnée avec le refus');

	}

	/**
	 * Le bac à sable refuse tout fichier dans le constructeur de page (`PageLib::common()`), que la page du refus traverse
	 * aussi : elle s'affiche, au lieu d'être refusée à son tour.
	 */
	public function testARefusedFileStillGetsItsPage() {

		MainSetting::$uploadOpen = FALSE;
		$_FILES = ['csv' => ['name' => 'zz.csv', 'type' => 'text/csv', 'tmp_name' => '/zz', 'error' => UPLOAD_ERR_OK, 'size' => 1]];

		$page = $this->open('http', ['user\User::sandbox.upload']);

		$this->assertEquals([$this->getMessage('user', 'User::sandbox.upload')], $page['titles']);

	}

	/** Un constructeur qui refuse toute page refuse aussi celle du refus : la réponse finit en texte, au lieu de la redemander sans fin */
	public function testARefusalInsideTheRefusedPageEnds() {

		$constructors = new \ReflectionProperty(\Page::class, 'constructors');
		$initial = $constructors->getValue();
		$passes = 0;

		\Page::construct(function() use(&$passes) {

			if(++$passes > 3) {
				throw new \Exception('la page du refus se redemande sans fin');
			}

			throw new \FailAction('quotation\Collect::closedAlready');

		});

		try {
			$output = $this->run('http', ['quotation\Collect::closedAlready']);
		} finally {
			$constructors->setValue(NULL, $initial);
		}

		$this->assertEquals('Collect::closedAlready: '.$this->getMessage('quotation', 'Collect::closedAlready')."\n", $output);
		$this->assertEquals(1, $passes);

		$this->open('http', ['quotation\Collect::closedAlready']);

	}

	public function testThePageAskedByItselfDoesNotExist() {

		new \ReflectionProperty(\Route::class, 'requestedWith')->setValue(NULL, 'http');

		$action = NULL;

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, 'error:refused'), new \stdClass());
		} catch(\Action $action) {
		}

		$this->assertTrue($action instanceof \NotExistsAction, 'sans refus à montrer, l\'adresse est inconnue');

	}

	public function testSeveralRefusalsAreListedOnce() {

		$page = $this->open('http', ['quotation\Collect::closedAlready', 'quotation\Collect::closedAlready', 'map\Zone::coordinates.redraw']);

		$this->assertEquals(["Votre demande n'a pas été prise en compte"], $page['titles']);
		$this->assertEquals([
			$this->getMessage('quotation', 'Collect::closedAlready').'<br/>'.$this->getMessage('map', 'Zone::coordinates.redraw'),
			'Revenez à la page précédente pour continuer.'
		], $page['lines'], 'chaque refus se lit une fois');

	}

	public function testRefusalWithoutSentenceKeepsItsNameSilent() {

		$page = $this->open('http', ['quotation\Collect::zzUnwritten']);

		$this->assertEquals(["Votre demande n'a pas été prise en compte"], $page['titles']);
		$this->assertEquals(['Revenez à la page précédente pour continuer.'], $page['lines']);
		$this->assertFalse(str_contains($page['response'], 'zzUnwritten'), 'le nom technique du refus reste hors de la réponse');

	}

	/** Une phrase écrite en paragraphes, souvent avec un bouton, ne se lit pas comme un titre */
	public function testRefusalWithParagraphsStaysUnderTheTitle() {

		$message = $this->getMessage('structure', 'Structure::notVerified');
		$this->assertTrue(str_contains($message, '<p>'), 'le refus choisi est écrit en paragraphes');

		$page = $this->open('http', ['structure\Structure::notVerified']);

		$this->assertEquals(["Votre demande n'a pas été prise en compte"], $page['titles']);
		$this->assertTrue(str_contains($page['html'], $message), 'le refus se lit dans la page');

	}

	public function testAjaxScriptsAndCommandLineAreUnchanged() {

		$message = $this->getMessage('quotation', 'Collect::closedAlready');

		$this->assertEquals('Collect::closedAlready: '.$message."\n\n", $this->run('cli', ['quotation\Collect::closedAlready']));

		foreach(['ajax', 'XMLHttpRequest', 'app'] as $requestedWith) {

			$answer = json_decode($this->run($requestedWith, ['quotation\Collect::closedAlready']), TRUE);

			if($this->assertTrue(is_array($answer), $requestedWith.' : la réponse est en JSON')) {
				$this->assertEquals(
					[['js', [['errors', [[['Collect::closedAlready', $message, NULL]]]]]]],
					$answer['__instructions'] ?? NULL,
					$requestedWith.' : la réponse porte le nom du refus, dont la page marque le champ, et sa phrase'
				);
			}

		}

	}

	private function getMessage(string $package, string $name): string {

		$fw = new \FailWatch();
		$message = $fw->getMessage($package, $name, []);
		$this->assertTrue($message !== NULL and $message !== '', $name.' a une phrase');

		return $message;

	}

	/** Les titres et les lignes de la page rendue, avec son HTML */
	private function open(string $requestedWith, array $fails): array {

		$html = $this->run($requestedWith, $fails);

		$this->assertEquals(1, preg_match('/<div class="[^"]*" data-error-page="refused">(.*?)<div class="util-signature-mascot">/s', $html, $block), 'le refus a sa page');

		preg_match_all('/<h1[^>]*>(.*?)<\/h1>/s', $block[1], $titles);
		preg_match_all('/<h2[^>]*>(.*?)<\/h2>/s', $block[1], $lines);

		return ['response' => $html, 'html' => $block[1], 'titles' => $titles[1], 'lines' => $lines[1]];

	}

	private function run(string $requestedWith, array $fails): string {

		new \ReflectionProperty(\Route::class, 'requestedWith')->setValue(NULL, $requestedWith);

		$fw = new \FailWatch();

		foreach($fails as $fail) {
			\Fail::log($fail);
		}

		return $this->capture(fn() => new \FailAction($fw)->run());

	}

	/** Toute la sortie : une vue ouvre son propre tampon (`ViewAction::run()`), que l'appelant referme avec le sien */
	private function capture(\Closure $callback): string {

		$level = ob_get_level();
		$output = '';

		ob_start();

		try {
			$callback();
		} finally {

			while(ob_get_level() > $level) {
				$output = ob_get_clean().$output;
			}

		}

		return $output;

	}

}
?>
