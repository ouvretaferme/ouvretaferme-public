<?php
namespace language;

/**
 * Le nouveau texte d'un message se range dans sa vue, un pluriel voisin compris, et un message au pluriel refuse un
 * texte seul. Un message déjà numéroté se retrouve dans une vue comme dans un fichier à espace de noms, où giveIds()
 * écrit \L::s(), et y garde sa barre une fois réécrit.
 *
 * Lancement : dev/test package=language file=Parser
 */
class ParserTest extends \Test {

	private string $path;

	public function setUp(): void {

		parent::setUp();

		$this->path = sys_get_temp_dir().'/language-parser-'.getmypid().'.u.php';

	}

	public function tearDown(): void {

		if(is_file($this->path)) {
			unlink($this->path);
		}

		parent::tearDown();

	}

	public function testTheNewTextReplacesTheOldOne(): void {

		file_put_contents($this->path, '<?php echo L::s(12, "Bonjour").L::s(13, "Au revoir"); ?>');

		ParserLib::replaceText($this->path, 12, 'Salut');

		$this->assertEquals([12 => 'Salut', 13 => 'Au revoir'], ParserLib::extractFromView($this->path), 'le nouveau texte n\'est pas rangé sous son numéro');

	}

	public function testANumberedMessageIsReadInANamespacedFile(): void {

		file_put_contents($this->path, '<?php namespace zz; echo \L::s(12, "Bonjour").\L::p(13, "%s panier", "%s paniers", 2); ?>');

		$this->assertEquals([12 => 'Bonjour', 13 => ['%s panier', '%s paniers']], ParserLib::extractFromView($this->path), 'un message numéroté n\'est pas retrouvé derrière \L');

	}

	public function testARewrittenMessageKeepsItsSlash(): void {

		file_put_contents($this->path, '<?php namespace zz; echo \L::s(12, "Bonjour"); ?>');

		ParserLib::replaceText($this->path, 12, 'Salut');

		$this->assertEquals('<?php namespace zz; echo \L::s(12, "Salut"); ?>', file_get_contents($this->path), 'la vue réécrite ne nomme plus la classe L');

	}

	public function testAPluralLetsItsNeighbourBeReplaced(): void {

		file_put_contents($this->path, '<?php echo L::s(12, "Bonjour").L::p(13, "%s panier", "%s paniers", 2); ?>');

		ParserLib::replaceText($this->path, 12, 'Salut');

		$this->assertEquals([12 => 'Salut', 13 => ['%s panier', '%s paniers']], ParserLib::extractFromView($this->path), 'le nouveau texte n\'est pas rangé à côté d\'un pluriel');

	}

	public function testASingleTextIsRefusedForAPlural(): void {

		file_put_contents($this->path, '<?php echo L::p(12, "%s panier", "%s paniers", 2); ?>');

		try {
			ParserLib::replaceText($this->path, 12, 'Salut');
			$this->assertFail('un texte seul remplace un pluriel');
		} catch(\Exception $e) {
			$this->assertEquals('Expected plural form for new text', $e->getMessage(), 'le refus ne dit pas ce qui est attendu');
		}

	}

}
?>
