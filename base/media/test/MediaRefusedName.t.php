<?php
namespace media;

/**
 * Une image que l'envoi refuse se nomme dans le refus, lot L-nouveau-sujet-toxique : plusieurs photos choisies d'un coup
 * se refusent une à une, et un refus sans nom ne dit pas laquelle reprendre. Le nom vient du fichier envoyé, et passe
 * échappé dans le message, qui s'affiche en HTML. Le refus de format du navigateur dit aussi les formats enregistrés, lot L-refus-photos-suite.
 *
 * Tout se joue dans la transaction de `TransactionTest`, annulée après chaque méthode : aucun média ne s'écrit.
 *
 * Lancement : dev/test package=media file=MediaRefusedName
 */
class MediaRefusedNameTest extends \dev\TransactionTest {

	const ALICE = 'decor.f1.admin@example.org';

	private \user\User $eUserInitial;

	protected function getTransactionModel(): \ModuleModel {
		return new MediaModel();
	}

	public function init(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();

		// `checkLogged()` le lit par défaut, et la ligne de commande ne le pose pas.
		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	public function testARefusedImageIsNamed(): void {

		if($this->logIn() === FALSE) {
			return;
		}

		\Upload::simulate('file', 'pas une image', 'zz<b>photo.png');

		$action = $this->runPage('media/index:put', ['type' => 'forum-photo']);

		$this->assertTrue($action instanceof \FailAction and $action->getFailWatch()->has('imageInvalid'), 'le fichier se refuse : '.get_class($action));

		$messages = $action instanceof \FailAction ? array_column($action->getFailWatch()->format(), 1) : [];

		$this->assertEquals([s("Le fichier {name} ne peut pas être enregistré comme image.", ['name' => 'zz&lt;b&gt;photo.png'])], $messages, 'le refus nomme le fichier, échappé');

		// Le navigateur reprend les messages, avec le nom à poser
		$javascript = new AlertUi()->getJavascript();

		$this->assertTrue(str_contains($javascript['imageUnreadable'], '{name}'), 'le message d\'image illisible attend le nom');
		$this->assertTrue(str_contains($javascript['imageTypeOne'], '{name}'), 'le refus de format attend le nom');

		// Le refus de format dit les formats que `MediaLib::putFile()` enregistre, lus dans le réglage, et le SVG qu'il rend en image
		foreach(MediaSetting::IMAGES_INPUT_TYPE as $type) {
			$this->assertTrue(str_contains($javascript['imageTypeOne'], strtoupper(image_type_to_extension($type, FALSE))), 'le refus de format dit '.image_type_to_extension($type, FALSE));
		}

		$this->assertTrue(str_contains($javascript['imageTypeOne'], 'SVG'), 'le refus de format dit SVG');

	}

	/**
	 * Un fichier posté en liste (`file[]`) n'est pas une image, et se refuse par le même message, sans nom. Un fichier
	 * arrivé incomplet garde le code 400 que l'envoi recevait déjà.
	 */
	public function testAFileThatDidNotArriveIsRefused(): void {

		if($this->logIn() === FALSE) {
			return;
		}

		\Upload::simulate('file', 'pas une image', 'photo.png', 0);

		$action = $this->runPage('media/index:put', ['type' => 'forum-photo']);

		$this->assertTrue($action instanceof \FailAction and $action->getFailWatch()->has('imageInvalid'), 'une liste se refuse : '.get_class($action));

		$_FILES = ['file' => ['name' => 'photo.png', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0]];

		$action = $this->runPage('media/index:put', ['type' => 'forum-photo']);

		$this->assertTrue($action instanceof \StatusAction, 'un fichier trop lourd rend un code d\'erreur : '.get_class($action));

	}

	private function logIn(): bool {

		$eUser = \user\User::model()
			->select(['id', 'firstName', 'lastName', 'vignette', 'visibility', 'status', 'email'])
			->whereEmail(self::ALICE)
			->get();

		if($this->assertDecorPresent($eUser->notEmpty(), 'le compte '.self::ALICE.', monté par dev/test package=structure file=Fixture') === FALSE) {
			return FALSE;
		}

		\user\ConnectionLib::setOnline($eUser);

		return TRUE;

	}

	/** Une action postée par la vraie page, ce qu'elle lève. */
	private function runPage(string $page, array $post): \Throwable {

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, 'POST');

		$_POST = $post;
		$_REQUEST = $_POST;

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, $page), new \stdClass());
		} catch(\Throwable $e) {
			return $e;
		} finally {
			$_POST = [];
			$_REQUEST = [];
			$method->setValue(NULL, $methodBefore);
		}

		return new \LogicException('l\'action '.$page.' n\'a rien levé');

	}

}
?>
