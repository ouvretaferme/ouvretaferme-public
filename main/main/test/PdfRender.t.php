<?php
namespace main;

/**
 * `PdfLib::render()` est le rendu commun des générateurs de PDF : il ne laisse rien dans le dossier temporaire,
 * ni le fichier vide que `tempnam()` crée, ni le PDF, et il lève quand `pdf.js` échoue au lieu de rendre une chaîne
 * vide qui passerait pour un document.
 *
 * Le rendu part vraiment dans Chrome, dans un dossier propre au test : le dossier temporaire du système reçoit en
 * même temps les rendus des autres processus. La page réussie est une adresse `data:`, sans serveur ni base ; la
 * page en échec est un port fermé, sur lequel la navigation de `pdf.js` lève.
 *
 * Lancement : dev/test package=main file=PdfRender
 */
class PdfRenderTest extends \Test {

	private string $directory;

	public function setUp(): void {

		$this->directory = sys_get_temp_dir().'/pdf-render-'.bin2hex(random_bytes(6));
		mkdir($this->directory);

	}

	public function tearDown(): void {

		foreach(glob($this->directory.'/*') as $path) {
			unlink($path);
		}

		rmdir($this->directory);

	}

	public function testRenderLeavesNoFileBehind(): void {

		if($this->assertDecorPresent(is_file('/usr/bin/google-chrome'), 'Chrome installé, que pdf.js lance') === FALSE) {
			return;
		}

		$content = PdfLib::render([
			'url' => 'data:text/html;charset=utf-8,'.rawurlencode('<meta charset="utf-8"/><p>Rendu</p>'),
		], $this->directory);

		$this->assertTrue(str_starts_with($content, '%PDF-'), 'le contenu rendu est un PDF');
		$this->assertEquals([], glob($this->directory.'/*'), 'aucun fichier laissé dans le dossier temporaire après un rendu réussi');

	}

	public function testFailedRenderThrowsAndLeavesNoFileBehind(): void {

		if($this->assertDecorPresent(is_file('/usr/bin/google-chrome'), 'Chrome installé, que pdf.js lance') === FALSE) {
			return;
		}

		$thrown = NULL;

		try {
			PdfLib::render(['url' => 'http://127.0.0.1:1/'], $this->directory);
		} catch(\Exception $e) {
			$thrown = $e->getMessage();
		}

		$this->assertTrue($thrown !== NULL and str_starts_with($thrown, 'PDF not generated'), 'un rendu en échec lève au lieu de rendre une chaîne vide');
		$this->assertEquals([], glob($this->directory.'/*'), 'aucun fichier laissé dans le dossier temporaire après un rendu en échec');

	}

}
?>
