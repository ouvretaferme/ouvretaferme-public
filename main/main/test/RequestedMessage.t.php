<?php
namespace main;

/**
 * Un message que l'adresse demande (`?success=`, `?error=`) ne fait jamais tomber la page. N'importe qui compose
 * l'adresse : un message qui compte ou qui nomme y arrive sans son option, et la page s'affiche alors sans message.
 *
 * Ce silence ne doit rien cacher d'autre. Un message ne se tait que s'il réclame une option, et chaque adresse écrite
 * dans le produit mène à un message qui s'affiche. Les deux cas lisent le code : ce qui est neuf y entre seul.
 *
 * Non joué ici : l'affichage de la bulle par `Lime.Alert`, qui se tait sur un texte vide, et une adresse dont le produit
 * compose la fin du message.
 *
 * Lancement : dev/test package=main file=RequestedMessage
 */
class RequestedMessageTest extends \Test {

	/** Les adresses du produit qui demandent un message que personne n'a écrit : leur geste ne confirme rien. */
	const UNWRITTEN = [];

	public function setUp() {

		// Un message de comptabilité lit la structure ouverte et son exercice, comme sur les pages qui l'affichent
		\structure\Structure::setConnected(new \structure\Structure([
			'id' => 1,
			'name' => 'Structure',
			'legalCountry' => new \user\Country(['id' => 1]),
			'legalPostcode' => '63000',
			'eFinancialYear' => new \financialYear\FinancialYear([
				'id' => 1,
				'startDate' => '2026-01-01',
				'endDate' => '2026-12-31',
				'accountingMode' => \financialYear\FinancialYear::CASH_RECEIPTS,
				'accountingType' => \financialYear\FinancialYear::CASH,
			]),
		]));

	}

	public function tearDown() {
		\structure\Structure::resetConnected();
	}

	public function testNoRequestedMessageBreaksThePage() {

		$messages = $this->getMessages();

		$written = 0;
		$silent = 0;
		$broken = [];
		$unexplained = [];
		$recorded = [];

		set_error_handler(function(int $code, string $message) use(&$recorded): bool {
			$recorded[] = $message;
			return TRUE;
		});

		try {

			foreach($messages as [$type, $message, $source]) {

				try {
					$text = $this->getRequested($type, $message);
				} catch(\Throwable $e) {
					$broken[] = $type.' '.$message.' : '.get_class($e);
					continue;
				}

				if($text !== '') {
					$written++;
					continue;
				}

				$silent++;

				// Sans le package des abonnements, qui porte leur texte, les refus d'offre n'ont rien à dire
				if(
					\structure\StructureSetting::hasSubscriptionPackage() === FALSE and
					str_contains($source, 'getFeatureMessage(')
				) {
					continue;
				}

				if(preg_match('/\$options\b|\bfn\s*\(\s*[^\s)]|\bfunction\s*\(\s*[^\s)]|=>\s*(NULL|\'\'),/', $source) === 0) {
					$unexplained[] = $type.' '.$message;
				}

			}

		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $broken, 'ces messages font tomber la page dont l\'adresse les demande');
		$this->assertEquals([], $recorded, 'une adresse composée à la main remplit le journal des erreurs');
		$this->assertEquals([], $unexplained, 'ces messages se taisent sans réclamer d\'option : ils sont cassés');

		// Une correction qui tairait tout passerait le cas : la plupart des messages s'écrivent sans option
		$this->assertTrue($silent > 0, 'aucun message ne réclame plus d\'option, ce cas n\'éprouve rien');
		$this->assertTrue($written > 5 * $silent, 'les messages ne s\'affichent plus : '.$written.' écrits, '.$silent.' muets');

	}

	public function testEveryAddressOfTheProductShowsItsMessage() {

		$read = 0;
		$unwritten = [];

		foreach([...\dev\SentinelLib::getFiles('.php'), ...\dev\SentinelLib::getFiles('.js')] as $file => $path) {

			if(str_contains($file, '/test/') or str_contains($file, '/vendor/')) {
				continue;
			}

			preg_match_all('/[?&\'"](success|error)=(?:\'\.(?:url|rawurl)encode\(\')?([A-Za-z]+[\\\\:]+[A-Z][\w\\\\:.]*\w)(?![\w\\\\:.])/', file_get_contents($path), $addresses, PREG_SET_ORDER);

			foreach($addresses as [, $type, $message]) {

				$read++;
				$message = str_replace('\\\\', '\\', $message);

				if($this->getRequested($type, $message) === '') {
					$unwritten[] = $file.' '.$message;
				}

			}

		}

		$this->assertTrue($read > 100, 'les adresses du produit ne se lisent plus : '.$read);

		sort($unwritten);

		$this->assertEquals(self::UNWRITTEN, $unwritten, 'ces adresses demandent un message qui ne s\'affiche pas, ou une déclaration ne sert plus');

	}

	public function testPageWithARequestedMessage() {

		$this->assertTrue(str_contains($this->getScript(['success' => 'amap\Customer::retired']), 'showStaticSuccess("'.addcslashes(\amap\AlertUi::getSuccess('Customer::retired'), '"').'")'), 'la page n\'affiche plus la réussite que son adresse demande');
		$this->assertTrue(str_contains($this->getScript(['success' => 'amap\Customer::invitedCollection']), 'showStaticSuccess("")'), 'la page affiche une réussite qui compte, sans son nombre');
		$this->assertTrue(str_contains($this->getScript(['error' => 'amap\Producer::creditCollection']), 'showStaticError("")'), 'la page affiche une erreur qui nomme, sans son nom');

	}

	/**
	 * Le produit qui oublie une option se trompe : son message ne se tait pas, que l'option se lise en argument ou par sa
	 * clé.
	 */
	public function testMissingOptionOfTheProductStillThrows() {

		$this->expectWarning('Undefined array key "missing"');

		foreach(['amap\Producer::creditCollection', 'amap\Producer::legal'] as $message) {

			$thrown = NULL;

			try {
				\util\TextUi::error($message);
			} catch(\TypeError $e) {
				$thrown = $e;
			}

			$this->assertTrue($thrown !== NULL, 'une option oubliée par le produit passe sans bruit : '.$message);

		}

	}

	/**
	 * Sans structure ouverte, un lien écrit dans un message ne se construit pas : la page tient, et la panne laisse sa
	 * trace.
	 */
	public function testBrokenMessageIsRecorded() {

		\structure\Structure::resetConnected();

		$recorded = [];

		set_error_handler(function(int $code, string $message) use(&$recorded): bool {
			$recorded[] = $message;
			return TRUE;
		});

		try {
			$text = \util\TextUi::requestedError('financialYear\FinancialYear::notClosed');
		} finally {
			restore_error_handler();
		}

		$this->assertEquals('', $text, 'un message cassé s\'affiche à moitié');
		$this->assertEquals(1, count(array_filter($recorded, fn(string $message) => str_contains($message, 'No connected structure'))), 'un message cassé se tait sans laisser de trace');

	}

	/**
	 * Le gestionnaire d'erreurs que la lecture pose rend tout autre avertissement à celui d'avant, et ne reste pas
	 * derrière elle.
	 */
	public function testErrorHandlerIsLentThenGivenBack() {

		$received = [];
		$handler = function(int $code, string $message) use(&$received): bool {
			$received[] = $message;
			return TRUE;
		};

		$read = new \ReflectionMethod(\util\TextUi::class, 'getRequested');

		set_error_handler($handler);

		try {

			$text = $read->invoke(NULL, function(): string {
				trigger_error('avertissement du message', E_USER_WARNING);
				return 'texte';
			});

			\util\TextUi::requestedSuccess('amap\Customer::invitedCollection');

			$after = get_error_handler();

		} finally {
			restore_error_handler();
		}

		$this->assertEquals('texte', $text, 'un avertissement sans gravité tait le message');
		$this->assertEquals(['avertissement du message'], $received, 'un avertissement levé par un message se perd');
		$this->assertTrue($after === $handler, 'un avertissement de la page lèverait une exception après un message sans option');

	}

	private function getRequested(string $type, string $message): string {
		return ($type === 'success') ? \util\TextUi::requestedSuccess($message) : \util\TextUi::requestedError($message);
	}

	/**
	 * Le script qu'écrit une page dont l'adresse porte ces arguments.
	 */
	private function getScript(array $address): string {

		$js = new \ReflectionProperty(\Asset::class, 'js');
		$jsInitial = $js->getValue();
		[$getInitial, $requestInitial] = [$_GET, $_REQUEST];

		$js->setValue(NULL, []);
		[$_GET, $_REQUEST] = [$address, $address];

		try {

			new \BaseTemplate();

			return implode("\n", array_filter($js->getValue(), fn($script) => is_string($script) and str_contains($script, 'showStatic')));

		} finally {
			$js->setValue(NULL, $jsInitial);
			[$_GET, $_REQUEST] = [$getInitial, $requestInitial];
		}

	}

	/**
	 * Les messages du produit, chacun avec le côté qui le rend et le code qui l'écrit :
	 * ['success', 'amap\Customer::retired', '\'Customer::retired\' => s(…)'].
	 */
	private function getMessages(): array {

		$messages = [];

		foreach(\dev\SentinelLib::getFiles('Alert.u.php') as $file => $path) {

			if(basename($file) !== 'Alert.u.php') {
				continue;
			}

			$code = file_get_contents($path);
			$lines = explode("\n", $code);

			$this->assertEquals(1, preg_match('/^namespace\s+([^;]+);/m', $code, $namespace), $file.' n\'a pas d\'espace de noms');

			foreach(['success' => 'getSuccess', 'error' => 'getError'] as $type => $name) {

				$class = '\\'.$namespace[1].'\AlertUi';

				if(method_exists($class, $name) === FALSE) {
					continue;
				}

				$method = new \ReflectionMethod($class, $name);
				$body = implode("\n", array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

				// Une branche réunit parfois plusieurs messages, et va jusqu'à la suivante
				$branches = preg_split('/^(?=\s*\'[A-Z]\w*::[\w.]+\'\s*(?:,\s*\'[A-Z]\w*::[\w.]+\'\s*)*,?\s*=>)/m', $body);

				foreach(array_slice($branches, 1) as $branch) {

					preg_match_all('/\'([A-Z]\w*::[\w.]+)\'/', substr($branch, 0, strpos($branch, '=>')), $keys);

					foreach($keys[1] as $key) {
						$messages[] = [$type, $namespace[1].'\\'.$key, $branch];
					}

				}

			}

		}

		return $messages;

	}

}
