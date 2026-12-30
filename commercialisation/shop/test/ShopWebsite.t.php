<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/website/test/EmbedFixture.php';

/**
 * La boutique posée sur un autre site internet : les codes que le producteur colle (`/shop/:website`) et le bloc qu'y
 * pose le script de l'intégration simple (`/shop/public/embed-limited.js`). Ces codes vivent sur des sites que le produit
 * ne corrige pas : leur texte se compare caractère par caractère, comme le bloc que le site hôte porte une fois le script
 * exécuté (`EmbedFixture::runEmbed()`). L'intégration complète a son test (`ShopEmbedScript`).
 *
 * Lancement : dev/test package=shop file=ShopWebsite
 */
class ShopWebsiteTest extends ShopPageFixtureTest {

	use \structure\PageReplayFixture;
	use \website\EmbedFixture;

	const EMBED = 'https://example.org/boutique';

	/** Un visiteur du site hôte, sans session sur Ouvretaferme. */
	private function callScript(Shop $eShop, array $get = [], \user\User $eUser = new \user\User()): \Throwable {
		return $this->replayPage('shop/public/embed-limited.js', NULL, 'GET', $eUser, ['id' => (string)$eShop['id']] + $get);
	}

	private function getScript(Shop $eShop, array $get = []): \DataAction {

		$thrown = $this->callScript($eShop, $get);

		if($thrown instanceof \DataAction === FALSE) {
			throw new \Exception('le script : '.$this->describeThrown($thrown));
		}

		return $thrown;

	}

	private function setName(Shop $eShop, string $name): void {

		// Sans build() : un nom que le formulaire n'envoie pas, posté à la main, est l'objet du cas
		Shop::model()->update($eShop, ['name' => $name]);

	}

	public function testBlockOnTheOtherSite(): void {

		$eShop = $this->createShop();
		$this->setName($eShop, 'L\'étal & <b>"zz"</b> \\ </script>');

		$url = ShopUi::domain().'/'.$eShop['fqn'];

		$links = [[
			'tag' => 'link',
			'rel' => 'stylesheet',
			'type' => 'text/css',
			'href' => \Lime::getUrl().'/static/main/website/css/widget.css',
		]];

		$title = '<h3><a href="'.$url.'" >L&#039;étal &amp; &lt;b&gt;&quot;zz&quot;&lt;/b&gt; \\ &lt;/script&gt;</a></h3>';
		$block = '<div class="website-widget-shop">'.$title.'<p>Cette boutique n\'est pas encore ouverte.</p></div>';

		$this->assertEquals(
			['links' => $links, 'blocks' => ['otf-limited' => $block]],
			$this->runEmbed($this->getScript($eShop)->get()),
			'un code collé sans target pose le bloc dans otf-limited'
		);

		$target = 'otf-limited-'.$eShop['id'];

		$this->assertEquals(
			['links' => $links, 'blocks' => [$target => $block]],
			$this->runEmbed($this->getScript($eShop, ['target' => $target])->get()),
			'le code collé avec son target pose le bloc dans son élément'
		);

		$this->createDate($eShop, NULL);

		$space = "\u{A0}\u{A0}";
		$block = '<div class="website-widget-shop">'.$title.'<div></div><div class="website-widget-shop-order"><a href="'.$url.'">&gt;'.$space.'Commander en ligne'.$space.'&lt;</a></div></div>';

		$this->assertEquals(
			['links' => $links, 'blocks' => [$target => $block]],
			$this->runEmbed($this->getScript($eShop, ['target' => $target])->get()),
			'une vente ouverte pose son lien de commande'
		);

	}

	public function testScriptWithoutCharset(): void {

		$eShop = $this->createShop();
		$this->setName($eShop, 'Élodie, 3 € l\'œuf');

		$action = $this->getScript($eShop);

		$this->assertEquals('application/javascript', $action->getContentType(), 'le script part sous son type');
		$this->assertTrue(mb_check_encoding($action->get(), 'ASCII'), 'un accent se lit pareil sur un site hôte qui n\'est pas en UTF-8');

	}

	public function testCarriageReturnInTheName(): void {

		$eShop = $this->createShop();
		$this->setName($eShop, "Boutique\rzz");

		$page = $this->runEmbed($this->getScript($eShop)->get());

		$this->assertTrue(str_contains($page['blocks']['otf-limited'] ?? '', ">Boutique\rzz</a>"), 'un retour chariot dans le nom n\'arrête pas le script');

	}

	public function testRefusedScript(): void {

		$eShop = $this->createShop();
		$forged = ['target' => 'a"b'];

		$this->assertTrue($this->callScript($eShop) instanceof \DataAction, 'témoin : la boutique ouverte à tous rend son script');
		$this->assertTrue($this->callScript($eShop, $forged) instanceof \NotExpectedAction, 'un target qui sortirait de sa chaine se refuse');

		// Sans build() : la réserve à un client que la structure n'a pas ferme la boutique à tout visiteur
		Shop::model()->update($eShop, ['limitCustomers' => [PHP_INT_MAX]]);

		foreach([[], $forged] as $get) {

			$thrown = $this->callScript($eShop, $get);

			$this->assertEquals(
				[\structure\ReplayWithoutActionException::class, ''],
				[get_class($thrown), ($thrown instanceof \structure\ReplayWithoutActionException) ? $thrown->output : NULL],
				'la boutique réservée ne répond rien au visiteur'.($get === [] ? '' : ', target refusé compris')
			);

		}

		$this->assertTrue($this->callScript($eShop, eUser: $this->getAdmin()) instanceof \DataAction, 'témoin : la structure qui tient la boutique réservée reçoit son script');

	}

	/** L'écran des codes, rendu par sa route pour l'administrateur de la structure. */
	private function getScreen(Shop $eShop): string {

		$thrown = $this->replayPage('shop/index', 'website', 'GET', $this->getAdmin(), [
			'id' => (string)$eShop['id'],
			'structure' => (string)$this->eStructure['id'],
		]);

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception('l\'écran des codes : '.$this->describeThrown($thrown));
		}

		return $this->renderReplayed($thrown, 'shop/index', 'website');

	}

	/** Les codes de l'écran, tels que le producteur les copie. */
	private function getCodes(string $h): array {

		preg_match_all('/<code>(.*?)<\/code>/s', $h, $matches);

		return array_map(fn(string $code) => html_entity_decode($code, ENT_QUOTES | ENT_HTML5), $matches[1]);

	}

	private function getPasted(Shop $eShop, string $mode): string {

		$target = 'otf-'.$mode.'-'.$eShop['id'];

		return '<script type="text/javascript">(function() { const element = document.createElement("script"); element.src = "'.ShopUi::domain().'/embed-'.$mode.'.js?id='.$eShop['id'].'&target='.$target.'"; document.getElementsByTagName("head")[0].appendChild(element); })()</script><div id="'.$target.'"></div>';

	}

	public function testCodesToPaste(): void {

		if($this->assertDecorPresent(\website\WebsiteLib::getByStructure($this->eStructure)->empty(), 'la structure '.$this->eStructure['id'].' du décor sans site') === FALSE) {
			return;
		}

		$eShop = $this->createShop();
		$create = '<a href="/website/manage?id='.$this->eStructure['id'].'" class="btn btn-primary">Créer mon site internet</a>';

		$h = $this->getScreen($eShop);

		$this->assertEquals([$this->getPasted($eShop, 'limited')], $this->getCodes($h), 'sans site ni page d\'intégration, le seul code est celui d\'un autre site');
		$this->assertEquals(1, substr_count($h, $create), 'sans site, l\'écran propose d\'en créer un');

		$fw = new \FailWatch();

		$eShop->build(['embedUrl'], ['embedUrl' => self::EMBED]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('boutique refusée : '.json_encode($fw->get())));

		ShopLib::update($eShop, ['embedUrl']);

		$this->createWebsite($this->eStructure);

		$h = $this->getScreen($eShop);

		$this->assertEquals([
			'@shop='.$eShop['id'],
			$this->getPasted($eShop, 'limited'),
			'@fullShop='.$eShop['id'],
			$this->getPasted($eShop, 'full'),
		], $this->getCodes($h), 'avec un site et une page d\'intégration, les deux codes de chaque intégration');

		$this->assertEquals(0, substr_count($h, $create), 'avec un site, plus rien à créer');
		$this->assertEquals(0, substr_count($h, 'data-copy-selector'), 'l\'écran des boutiques n\'a pas de bouton « Copier »');

	}

}
?>
