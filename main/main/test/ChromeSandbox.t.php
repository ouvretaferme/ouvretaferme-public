<?php
namespace main;

/**
 * Le bac à sable du Chrome des PDF et des images (`main/main/nodejs/browser.js`) : Chrome démarre avec, et un système
 * qui le lui refuse ne prive personne de son document, mais se signale une fois par jour.
 *
 * Le refus du système se joue par un script que node charge avant le lanceur : il note les arguments de chaque
 * lancement et, sur demande, fait sortir aussitôt en erreur celui qui garde le bac à sable, comme Chrome le fait.
 *
 * Lancement : dev/test package=main file=ChromeSandbox
 */
class ChromeSandboxTest extends \Test {

	private string $directory;
	private ?string $alert = NULL;

	public function setUp(): void {

		parent::setUp();

		$this->directory = sys_get_temp_dir().'/zz-chrome-sandbox-'.random_int(100000, 999999);
		mkdir($this->directory);

		file_put_contents($this->directory.'/launch.js', "
			const processes = require('child_process');
			const spawn = processes.spawn;
			const descriptors = require('fs').readdirSync('/proc/self/fd').map(descriptor => {
				try {
					return require('fs').readlinkSync('/proc/self/fd/' + descriptor);
				} catch(e) {
					return '';
				}
			});
			processes.spawn = (command, args, options) => {
				if(command !== '/usr/bin/google-chrome') {
					return spawn(command, args, options);
				}
				const isOpen = args.includes('--no-sandbox');
				require('fs').appendFileSync('".$this->directory."/launches', (isOpen ? 'sans' : 'avec') + '\\n');
				require('fs').writeFileSync('".$this->directory."/descriptors', descriptors.join('\\n'));
				return spawn((process.env.ZZ_CHROME_REFUSED === '1' && isOpen === false) ? '/bin/false' : command, args, options);
			};
		");

		// Celle du poste revient après le test, pour qu'il ne fasse pas taire une vraie alerte
		$this->alert = \Cache::redis()->get(self::getAlertKey()) ?: NULL;
		\Cache::redis()->delete(self::getAlertKey());

	}

	public function tearDown(): void {

		\Cache::redis()->delete(self::getAlertKey());

		if($this->alert !== NULL) {
			\Cache::redis()->set(self::getAlertKey(), 1, 86400);
		}

		array_map(unlink(...), glob($this->directory.'/*'));
		rmdir($this->directory);

		parent::tearDown();

	}

	public function testChromeStartsWithItsSandbox(): void {

		if($this->hasChrome() === FALSE) {
			return;
		}

		foreach($this->getRenders() as $name => $render) {

			[$code, $launches, $warnings] = $this->play($render);

			$this->assertEquals(0, $code, $name.' : le rendu aboutit');
			$this->assertEquals('avec', first($launches), $name.' : Chrome démarre avec son bac à sable');

			// Un conteneur sans réglage le refuse pour de bon, et le second lancement est alors le bon
			if(is_file('/.dockerenv') === FALSE) {
				$this->assertEquals(['avec'], $launches, $name.' : ce système l\'accorde');
			}

			$this->assertEquals([], $warnings, $name.' : rien à signaler');

		}

	}

	public function testARefusedSandboxStillRendersAndIsReportedOnce(): void {

		if($this->hasChrome() === FALSE) {
			return;
		}

		$reported = [];

		foreach($this->getRenders() as $name => $render) {

			[$code, $launches, $warnings] = $this->play($render, isRefused: TRUE);

			$this->assertEquals(0, $code, $name.' : le rendu aboutit quand même');
			$this->assertEquals(['avec', 'sans'], $launches, $name.' : Chrome est relancé sans');

			$reported = array_merge($reported, $warnings);

		}

		$this->assertEquals(is_file('/.dockerenv') ? [] : [ChromeLib::UNPROTECTED], $reported, 'deux rendus, une seule alerte, aucune dans un conteneur');

	}

	/**
	 * Le programme lancé ne reçoit aucune connexion de PHP : celles à la base et à Redis sont déjà authentifiées, et Chrome
	 * ouvre des pages qui viennent de l'extérieur.
	 */
	public function testTheProgramInheritsNoConnection(): void {

		if($this->hasChrome() === FALSE) {
			return;
		}

		foreach($this->getRenders() as $name => $render) {

			[$code] = $this->play($render);

			$connections = self::getConnections();

			$this->assertTrue(count($connections) >= 2, $name.' : PHP tient ses connexions à la base et à Redis pendant le rendu');
			$this->assertEquals(0, $code, $name.' : le rendu aboutit');

			$descriptors = file($this->directory.'/descriptors', FILE_IGNORE_NEW_LINES);

			$this->assertTrue(count($descriptors) >= 3, $name.' : le programme lit ses propres descripteurs');
			$this->assertEquals([], array_values(array_intersect($connections, $descriptors)), $name.' : aucune connexion de PHP ne lui parvient');

		}

	}

	/** Les connexions que ce processus tient ouvertes, chacune par le numéro que le système lui donne (`socket:[…]`). */
	private static function getConnections(): array {

		$connections = [];

		foreach(scandir('/proc/self/fd') as $descriptor) {

			// scandir() rend aussi son propre descripteur, refermé avant cette lecture
			$target = ctype_digit($descriptor) ? @readlink('/proc/self/fd/'.$descriptor) : FALSE;

			if($target !== FALSE and str_starts_with($target, 'socket:')) {
				$connections[] = $target;
			}

		}

		return $connections;

	}

	private function hasChrome(): bool {
		return $this->assertDecorPresent(is_file('/usr/bin/google-chrome'), 'Chrome installé, que browser.js lance') !== FALSE;
	}

	/** Les deux scripts qui lancent Chrome, chacun par son rendu le plus court. */
	private function getRenders(): array {

		$domain = (string)\Lime::getDomain();

		return [
			'pdf.js' => [ChromeLib::PDF, ['url' => 'data:text/html,zz', 'destination' => $this->directory.'/zz.pdf', 'cutOff' => '0', 'domain' => $domain]],
			'image.js' => [ChromeLib::IMAGE, ['check' => '1', 'cutOff' => '0', 'domain' => $domain]],
		];

	}

	private function play(array $render, bool $isRefused = FALSE): array {

		$warnings = [];

		@unlink($this->directory.'/launches');

		$initial = getenv('NODE_OPTIONS');

		putenv('NODE_OPTIONS=--require='.$this->directory.'/launch.js');
		putenv('ZZ_CHROME_REFUSED='.($isRefused ? '1' : '0'));

		set_error_handler(function(int $level, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			$code = ChromeLib::run($render[0], $render[1], $output);
		} finally {
			restore_error_handler();
			putenv($initial === FALSE ? 'NODE_OPTIONS' : 'NODE_OPTIONS='.$initial);
			putenv('ZZ_CHROME_REFUSED');
		}

		return [$code, file($this->directory.'/launches', FILE_IGNORE_NEW_LINES), $warnings];

	}

	private static function getAlertKey(): string {
		return ChromeLib::PREFIX.'unprotected';
	}

}
?>
