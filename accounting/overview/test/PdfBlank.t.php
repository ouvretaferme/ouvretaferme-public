<?php
namespace overview;

/**
 * Sous la page vide d'un test (`\main\PdfLib::setBlank()`), aucun générateur de PDF ne lance `pdf.js`.
 *
 * La page vide ne se lisait que dans `\main\PdfLib::build()`. Les générateurs de la comptabilité et de la facturation
 * électronique, qui n'appellent que `\main\PdfLib::render()`, lançaient donc un vrai Chrome sur une adresse qui ne voit
 * pas la transaction du test.
 *
 * Le domaine de l'instance est retiré le temps du cas : `\main\PdfLib::execute()`, le seul lanceur de `pdf.js`, lève
 * alors avant de lancer quoi que ce soit. Un générateur qui l'atteint se reconnaît à cette erreur, sans attendre Chrome.
 *
 * Lancement : dev/test package=overview file=PdfBlank
 */
class PdfBlankTest extends \Test {

	private const LAUNCHED = 'The domain of the instance is unknown, pdf.js is not launched';

	private ?string $domain;

	public function setUp(): void {

		$property = new \ReflectionProperty(\Lime::class, 'domain');

		$this->domain = $property->getValue();
		$property->setValue(NULL, NULL);

	}

	public function tearDown(): void {

		\main\PdfLib::setBlank(FALSE);

		new \ReflectionProperty(\Lime::class, 'domain')->setValue(NULL, $this->domain);

	}

	/** Le témoin : sans la page vide, chaque générateur atteint le lanceur, et le cas suivant sait donc le voir. */
	public function testEachGeneratorReachesTheLauncher(): void {

		$this->assertEquals([
			'main' => self::LAUNCHED,
			'overview' => self::LAUNCHED,
			'financialYear' => self::LAUNCHED,
			'invoicing' => self::LAUNCHED,
		], $this->generate(), 'sans page vide, chaque générateur demande son rendu à pdf.js');

	}

	public function testNoGeneratorLaunchesUnderBlank(): void {

		\main\PdfLib::setBlank(TRUE);

		$this->assertEquals([
			'main' => '%PDF-',
			'overview' => '%PDF-',
			'financialYear' => '%PDF-',
			'invoicing' => '%PDF-',
		], $this->generate(), 'sous la page vide, chaque générateur rend un PDF sans lancer pdf.js');

	}

	/**
	 * Ce que rend chaque générateur : l'en-tête de son document, ou le message de l'erreur qu'il lève.
	 *
	 * @return array<string, string>
	 */
	private function generate(): array {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F5);
		$url = '/'.uniqid();

		$generators = [
			'main' => fn() => \main\PdfLib::build($url.'-main'),
			'overview' => fn() => \overview\PdfLib::build($url.'-overview', NULL, NULL, NULL),
			'financialYear' => fn() => \financialYear\FecPdfLib::generateAttestation($eStructure),
			'invoicing' => fn() => \invoicing\PdfLib::build($url.'-invoicing'),
		];

		$results = [];

		foreach($generators as $name => $generator) {

			try {
				$results[$name] = substr($generator(), 0, 5);
			} catch(\Exception $e) {
				$results[$name] = $e->getMessage();
			}

		}

		return $results;

	}

}
?>
