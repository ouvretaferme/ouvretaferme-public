<?php
namespace dev;

/**
 * `str_utf8()` écarte d'un texte les octets qui ne sont pas de l'UTF-8 et garde tout le reste, y compris quand le texte
 * s'arrête au milieu de son dernier caractère. Le cadriciel y passe chaque adresse et chaque champ reçus : un lien coupé
 * par une messagerie perdait sa recherche entière, ou ouvrait la page d'accueil quand la coupure tombait dans l'adresse.
 *
 * Lancement : dev/test package=dev file=Utf8
 */
class Utf8Test extends \Test {

	private int|string $substitute;
	private array $inputs;

	public function setUp(): void {
		$this->substitute = mb_substitute_character();
		$this->inputs = [$_GET, $_POST, $_REQUEST];
	}

	public function tearDown(): void {
		mb_substitute_character($this->substitute);
		[$_GET, $_POST, $_REQUEST] = $this->inputs;
	}

	public function testCutLastCharacter(): void {

		foreach(['é', '€', '😀'] as $character) {

			for($length = 1; $length < strlen($character); $length++) {
				$this->assertEquals('Récolte ', $this->clean('Récolte '.substr($character, 0, $length)), 'le texte avant « '.$character.' » coupé à '.$length.' octet(s)');
			}

		}

	}

	public function testOnlyACutCharacter(): void {
		$this->assertTrue($this->clean("\xC3") === '', 'un texte fait du seul octet coupé rend un texte vide');
	}

	public function testInvalidBytes(): void {

		$texts = [
			'en tête' => "\xE9abcd",
			'au milieu' => "ab\xE9cd",
			'en fin' => "abcd\xFF",
			'en plusieurs endroits' => "a\xE9b\x80c\xFFd",
			'forme trop longue de « / »' => "ab\xC0\xAFcd",
			'moitié d\'une paire UTF-16' => "ab\xED\xA0\x80cd",
			'code au-delà de U+10FFFF' => "ab\xF5\x80\x80\x80cd",
		];

		foreach($texts as $case => $text) {
			$this->assertEquals('abcd', $this->clean($text), 'octets invalides, '.$case);
		}

	}

	public function testValidTextIsKept(): void {

		foreach(['', 'Récolte de crème brûlée à 3 €', '😀', "a\x00b", "a\u{FFFD}b", "ligne\r\nsuivante\t"] as $text) {
			$this->assertEquals($text, $this->clean($text), 'un texte valide ne change pas : '.json_encode($text));
		}

	}

	public function testEveryValueOfAnArray(): void {

		$values = [
			'search' => "caf\xC3",
			'page' => '2',
			'lines' => [
				["cr\xE8me", 'pain'],
				['note' => "th\xC3"],
			],
		];

		array_utf8($values);
		array_walk_recursive($values, fn(mixed &$value) => $value = $this->getReadable($value));

		$this->assertEquals([
			'search' => 'caf',
			'page' => '2',
			'lines' => [
				['crme', 'pain'],
				['note' => 'th'],
			],
		], $values);

	}

	/**
	 * Le caractère de remplacement de mbstring vaut pour tout le processus.
	 */
	public function testSettingIsGivenBack(): void {

		mb_substitute_character(0x2A);

		$this->assertEquals('abcd', $this->clean("ab\xE9cd"));
		$this->assertEquals(0x2A, mb_substitute_character());

	}

	public function testCutAddress(): void {

		$this->assertEquals('zz-page-absente', $this->getRequested('/zz-page-absente'), 'témoin, l\'adresse entière');
		$this->assertEquals('zz-page-absente', $this->getRequested("/zz-page-absente\xC3"), 'une adresse coupée ne devient pas celle de l\'accueil');

	}

	public function testCutFields(): void {

		$_GET = ['search' => "caf\xC3"];
		$_POST = ['name' => "cr\xC3"];
		$_REQUEST = $_GET + $_POST;

		// La route s'arrête là où elle poserait ses gestionnaires d'erreur, juste après avoir nettoyé ce qu'elle a reçu
		$route = new class extends \HttpRoute {

			public function __construct() {
			}

			protected function handleErrors(): void {
				throw new \Exception('route arrêtée par le test');
			}

		};

		try {
			$route->run();
			$this->assertFail('la route ne s\'est pas arrêtée');
		} catch(\Exception $e) {
			$this->assertEquals('route arrêtée par le test', $e->getMessage());
		}

		$this->assertEquals('caf', $this->getReadable($_GET['search']), 'un champ de l\'adresse');
		$this->assertEquals('cr', $this->getReadable($_POST['name']), 'un champ de formulaire');
		$this->assertEquals('caf cr', $this->getReadable($_REQUEST['search'].' '.$_REQUEST['name']), 'les deux réunis');

	}

	private function clean(string $text): mixed {

		str_utf8($text);

		return $this->getReadable($text);

	}

	/**
	 * Un échec affiche la valeur reçue, et des octets invalides y feraient tomber les outils qui lisent cette sortie.
	 */
	private function getReadable(mixed $value): mixed {
		return (is_string($value) and mb_check_encoding($value, 'UTF-8') === FALSE) ? 'octets invalides '.bin2hex($value) : $value;
	}

	/**
	 * L'adresse que le cadriciel retient d'une requête, jouée dans un processus. Une méthode HTTP inconnue arrête la
	 * requête une fois l'adresse lue, avant qu'une session s'ouvre en base.
	 */
	private function getRequested(string $address): mixed {

		// La fonction d'arrêt de ce code passe avant celles du cadriciel, et `exit` les retient : seule l'adresse sort
		$code = '
			$_SERVER["SERVER_NAME"] = $_SERVER["HTTP_HOST"] = "localhost";
			$_SERVER["REQUEST_METHOD"] = "ZZ";
			$_SERVER["REQUEST_URI"] = '.var_export(str_replace('%2F', '/', rawurlencode($address)), TRUE).';
			$_GET = $_REQUEST = ["limeName" => rawurldecode($_SERVER["REQUEST_URI"])];
			$_SERVER["QUERY_STRING"] = "limeName=".$_SERVER["REQUEST_URI"];
			register_shutdown_function(function() {
				while(ob_get_level() > 0) {
					ob_end_clean();
				}
				echo json_encode(defined("LIME_PAGE_REQUESTED") ? LIME_PAGE_REQUESTED : "adresse non lue");
				exit;
			});
			require '.var_export(LIME_DIRECTORY.'/framework/lime.php', TRUE).';
		';

		return json_decode($this->runProgram([PHP_BINARY, '-r', $code], getenv())['output'], TRUE);

	}

}
?>
