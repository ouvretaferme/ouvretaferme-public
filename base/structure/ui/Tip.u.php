<?php
namespace structure;

class TipUi {

	/**
	 * Une astuce qui présente une fonctionnalité se pose en affiche ; une aide posée sur un écran
	 * déjà rempli, en util-block-info, que le design system réserve à ce cas. L'identifiant porte le nom
	 * de l'astuce : un panneau ouvert sur une page qui a déjà la sienne en montre deux, et « Masquer »
	 * retire celle qu'on a cliquée. Posée seule sur un écran vide, elle ne se masque pas : l'écran n'aurait plus rien.
	 * `$action` porte le geste qu'un package fermé ajoute à son astuce, dont ce package publié ne connaît pas l'adresse.
	 */
	public function getTip(Structure $eStructure, string $tip, bool $closable = TRUE, string $action = ''): string {

		$content = $this->getContent($eStructure, $tip);

		$buttons = $action.$content['buttons'];
		$buttons .= $this->getHelp($tip) ?? '';

		if($closable) {
			$buttons .= '<a data-ajax="/structure/tip:close?id='.$tip.'" data-ajax-method="get" class="btn btn-outline-primary">'.\Asset::icon('x-lg').' '.s("Masquer").'</a>';
		}

		if($content['info']) {

			$h = '<div id="tip-'.$tip.'" class="util-block-info">';
				$h .= '<h4>'.$content['title'].'</h4>';
				$h .= $content['content'];
				$h .= '<div class="flex-buttons">'.$buttons.'</div>';
			$h .= '</div>';

		} else {

			$h = '<div id="tip-'.$tip.'" class="util-start-wrapper">';
				$h .= \main\DesignUi::getStartPoster(
					title: $content['title'],
					word: $content['word'],
					content: $content['content'],
					buttons: $buttons,
					// L'itinéraire technique a ses cultures en rang, du semis à la récolte, le prévisionnel financier sa feuille de comptes,
					// l'ampoule les outils que la communauté construit, le panneau les astuces de vente et de gestion.
					friend: match($tip) {
						'sequence-weeks' => 'itineraire',
						'series-forecast-help' => 'previsionnel',
						'build-beta' => 'ampoule',
						default => 'panneau'
					},
					// Une astuce qui présente un écran changé le montre : sa capture prend la place de l'ami.
					art: $content['art']
				);
			$h .= '</div>';

		}

		return $h;

	}

	/**
	 * Le bouton qui mène à l'aide ou à la ressource de l'astuce, par `/structure/tip:click`, qui compte le
	 * clic puis redirige vers `TipLib::getLink()`. Une astuce a ce bouton si et seulement si elle a ce
	 * lien : `TipSentinel` compare les deux.
	 */
	public function getHelp(string $tip): ?string {

		$url = '/structure/tip:click?id='.$tip;

		// Les photos sont le geste de leur astuce, les aides en accompagnent un autre.
		return match($tip) {
			'selling-photo' => '<a href="'.$url.'" data-ajax-navigation="never" target="_blank" class="btn btn-primary">'.s("Voir les photos").'</a>',
			'selling-market-start', 'selling-wallet', 'accounting-pre-accounting-fec' => \learning\HelpUi::getButton($url, blank: TRUE),
			default => NULL
		};

	}

	private function getContent(Structure $eStructure, string $fqn): array {

		$default = [
			'word' => '',
			'buttons' => '',
			'info' => FALSE,
			'art' => '',
		];

		switch($fqn) {

			case 'build-beta' :

				$accent = ['accent' => '<strong class="util-start-word">'];

				$h = '<p>'.s("Découvrez les outils que les membres ont créés autour de {siteName} et partagez le vôtre si vous en développez un.").'</p>';
				$h .= '<ul>';
					$h .= '<li>'.s("<accent>Découvrez les applications</accent> développées par d'autres membres de {siteName}", $accent).'</li>';
					$h .= '<li>'.s("<accent>Partagez votre application</accent> pour que d'autres membres s'en servent", $accent).'</li>';
					$h .= '<li>'.s("<accent>Consultez les ressources</accent> pour vous aider à concrétiser vos idées d'applications", $accent).'</li>';
				$h .= '</ul>';
				$h .= '<p>'.s("L'espace <name>Communauté</name> est en bêta.", ['name' => '<i>']).'</p>';

				return [
					'title' => s("Bienvenue dans les applications de {siteName}"),
					'word' => s("applications"),
					'content' => $h,
				] + $default;

			case 'build-contribute' :

				$accent = ['accent' => '<strong class="util-start-word">'];

				$h = '<p>'.s("Cet espace s'adresse à celles et ceux qui souhaitent développer directement dans le code source de {siteName}.").'</p>';
				$h .= '<ul>';
					$h .= '<li>'.s("<accent>Installez {siteName}</accent> en local sur votre ordinateur", $accent).'</li>';
					$h .= '<li>'.s("<accent>Définissez les contours de votre contribution</accent> avec l'équipe de {siteName}", $accent).'</li>';
					$h .= '<li>'.s("<accent>Modifiez le code source du logiciel</accent> en suivant les règles de contribution", $accent).'</li>';
				$h .= '</ul>';
				$h .= '<p>'.s("L'espace <name>Communauté</name> est en bêta.", ['name' => '<i>']).'</p>';

				return [
					'title' => s("Bienvenue dans l'espace de contribution au code source de {siteName}"),
					'word' => s("contribution"),
					'content' => $h,
				] + $default;

			case 'selling-photo' :

				return [
					'title' => s("Des photos libres de droit pour vos produits"),
					'word' => s("photos libres de droit"),
					'content' => '<p>'.s("Illustrez vos produits avec les photos des principaux légumes que l'équipe de {siteName} met à votre disposition.").'</p>',
				] + $default;

			case 'selling-market-start' :

				return [
					'title' => s("La caisse enregistreuse"),
					'word' => s("caisse enregistreuse"),
					'content' => '<p>'.s("Enregistrez les ventes de vos marchés sur une tablette ou un téléphone, à plusieurs vendeurs en même temps. La caisse respecte les obligations d'inaltérabilité, de sécurisation, de conservation et d'archivage des données, et alimente votre comptabilité si vous la tenez sur {siteName}.").'</p>',
				] + $default;

			case 'selling-purchase' :

				$h = '<p>'.s("Notez les produits que vous achetez pour les revendre. Ils viennent en déduction des ventes dans les analyses, et les exports CSV les distinguent.").'</p>';
				$h .= '<p>'.s("Ils n'entrent pas dans votre comptabilité, où ce sont les factures de vos fournisseurs qui comptent.").'</p>';

				return [
					'title' => s("Les achats"),
					'word' => s("achats"),
					'content' => $h,
				] + $default;

			case 'selling-catalog-start' :

				return [
					'title' => s("Les catalogues de produits"),
					'word' => s("catalogues de produits"),
					'content' => '<p>'.s("Tenez vos disponibilités à un seul endroit, et partagez la même gamme et les mêmes stocks entre plusieurs boutiques. Chaque produit d'un catalogue a son stock, sa mise en avant et ses restrictions de commande.").'</p>',
				] + $default;

			case 'selling-wallet' :

				$h = '<p>'.s("Enregistrez les avances de vos clients particuliers, qu'ils dépensent ensuite dans vos boutiques. Vous activez la cagnotte client par client, son historique est conservé, et elle est reprise dans votre comptabilité si vous la tenez sur {siteName}.").'</p>';

				// Sans cagnotte ouverte, l'affiche tient lieu d'écran : son geste est d'en ouvrir une.
				if($eStructure->conf(Feature::class)['hasWallet'] === FALSE) {
					$h .= '<p>'.s("Pour essayer les cagnottes avant de les proposer à vos clients, créez une structure de test ou <demo>utilisez la démo</demo> (<link>lire les bonnes pratiques pour tester {siteName}</link>).", ['demo' => '<a href="'.Structure::DEMO_URL.'/cagnottes">', 'link' => \learning\HelpUi::getLinkOpening(\learning\HelpUi::url('obtenir-aide'))]).'</p>';
					$buttons = '<a href="/payment/wallet:enable?structure='.$eStructure['id'].'" class="btn btn-primary">'.s("Activer la cagnotte pour un client").'</a>';
				} else {
					$buttons = '<a href="/selling/configuration:updateWallet?id='.$eStructure['id'].'" class="btn btn-primary">'.s("Paramétrer les cagnottes").'</a>';
				}

				return [
					'title' => s("Les cagnottes"),
					'word' => s("cagnottes"),
					'content' => $h,
					'buttons' => $buttons,
				] + $default;

			case 'sequence-weeks' :

				return [
					'title' => s("Un seul itinéraire technique par espèce"),
					'word' => s("itinéraire technique"),
					'content' => '<p>'.s("Une série créée depuis cet itinéraire peut démarrer une autre semaine : toutes ses interventions se décalent d'autant. Un seul itinéraire de radis suffit pour des séries semées à des semaines différentes.").'</p>',
				] + $default;

			case 'series-forecast-help' :

				$h = '<p>'.s("Le prévisionnel financier met face à face ce que vous comptez vendre et ce que votre production peut donner.").'</p>';
				$h .= '<p>'.s("Saisissez pour chaque espèce votre objectif de vente, votre prix et la part que vous vendez aux particuliers et aux professionnels. Vous obtenez le chiffre d'affaires que vous visez, à comparer avec ce que votre plan de culture peut produire.").'</p>';

				return [
					'title' => s("Le prévisionnel financier"),
					'word' => s("prévisionnel financier"),
					'content' => $h,
				] + $default;

			case 'accounting-invoice-cashflow' :

				return [
					'title' => s("Rapprochez factures et opérations bancaires"),
					'content' => '<p>'.s("Quand vous validez un rapprochement, la facture est marquée payée, avec son mode et sa date de paiement.").'</p>',
					'info' => TRUE,
				] + $default;

			case 'accounting-pre-accounting-fec' :

				return [
					'title' => s("La précomptabilité"),
					'word' => s("précomptabilité"),
					'content' => '<p>'.s("Préparez vos ventes, factures et opérations de caisse pour une comptabilité au Plan Comptable Agricole, jusqu'au fichier FEC à importer dans votre logiciel comptable.").'</p>',
				] + $default;

			case 'accounting-custom-account' :

				return [
					'title' => s("Personnalisez votre plan comptable"),
					'content' => '<p>'.s("Créez vos propres numéros de compte, un compte courant par associé par exemple, et choisissez le journal par défaut de chaque compte. Tous ceux qui saisissent la comptabilité suivent alors les mêmes règles.").'</p>',
					'info' => TRUE,
				] + $default;

			default:
				throw new \Exception('Invalid tip \''.$fqn.'\'');

		}

	}

}
?>
