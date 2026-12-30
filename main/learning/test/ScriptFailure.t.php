<?php
namespace learning;

require_once __DIR__.'/../../main/test/ScriptFailureFixture.php';

/**
 * Trois gestes qu'un script enregistre dès qu'ils sont faits : le fichier joint à une leçon, la case « Constatée » du suivi et
 * l'e-mail de test du partage. Quand la réponse n'arrive pas, la personne le lit. La feuille signée et les certificats de
 * VIVEA ont le même cas dans `DateSheet.t.php` et `DateCertificate.t.php`.
 *
 * Sans base. Lancement : dev/test package=learning file=ScriptFailure
 */
class ScriptFailureTest extends \Test {

	use \main\ScriptFailureFixture;

	public function testUnsavedAttachmentIsSaid(): void {

		$screen = new AttachmentUi()->getEditor(new Lesson(['id' => PHP_INT_MAX, 'cAttachment' => new \Collection()]));

		$this->assertEquals([['/learning/attachment:doUpload'], ['La panne.'], FALSE], $this->play($screen, '
			const input = get(`[type="file"]`);
			input.files = [new Blob(["%PDF"])];
			leave(input);
			await breakDown(0);
			return [requests.map(({url}) => url), shown, input.disabled];
		'), 'le dépôt d\'un fichier, et le bouton se rouvre');

	}

	public function testUnsavedCheckIsSaid(): void {

		$screen = '
			<div class="util-table-row">
				<input type="checkbox" oninput="LearningTrack.check(this)" data-course="1" data-lesson="2" data-user="3">
			</div>
		';

		$this->assertEquals([['/learning/progress:doCheck'], ['La panne.']], $this->play($screen, '
			click(get("input"));
			await breakDown(0);
			return [requests.map(({url}) => url), shown];
		'), 'la case « Constatée »');

	}

	public function testUnsentTestMailIsSaid(): void {

		$this->assertEquals([['/learning/course:doShareTestMail'], ['La panne.']], $this->play('<form><a onclick="LearningShare.test(this)">Envoyer un e-mail de test</a></form>', '
			click(get("a"));
			await breakDown(0);
			return [requests.map(({url}) => url), shown];
		'), 'l\'e-mail de test');

	}

	private function play(string $screen, string $scenario): ?array {
		return $this->playFailure(['main/learning/static/js/learning.js'], $screen, $scenario);
	}

}
?>
