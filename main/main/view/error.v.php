<?php
// `data-error-page` dit à un outil qui mesure les écrans (`.claude/recette/contre.py`) qu'il est tombé sur
// une page d'erreur, sans dépendre d'un titre qui se traduit.
new AdaptativeView('403', function($data, BaseTemplate $t) {

	$t->title = s("La page n'est pas accessible");

	$h = '<div class="text-center" data-error-page="403">';
		$h .= '<br/><br/>';
		$h .= \main\DesignUi::getErrorTitle(s("Vous n'êtes pas autorisé à afficher cette page !"));
		$h .= '<h2>'.s("Essayez de revenir à la page précédente pour continuer votre navigation.").'</h2>';
			$h .= '<div class="util-signature-mascot">'.\Asset::svg('main', 'friends/oiseau.svg').'</div>';
		$h .= '<br/><br/>';
	$h .= '</div>';

	$t->header = $h;

});

// Le refus d'un visiteur sans session sur le bac à sable (`PageLib::refuseAnonymous()`)
new AdaptativeView('403Sandbox', function($data, BaseTemplate $t) {

	$t->title = s("La page n'est pas accessible");

	$h = '<div class="text-center mt-2 mb-2" data-error-page="403">';
		$h .= \main\DesignUi::getErrorTitle(s("Vous n'êtes pas connecté au bac à sable"));
		$h .= '<h2>'.s("Demandez un lien d'accès depuis <link>{host}</link>, à chaque visite.", ['host' => parse_url(\main\MainSetting::$productionOrigin, PHP_URL_HOST), 'link' => '<a href="'.\main\MainSetting::$productionOrigin.'">']).'</h2>';
			$h .= '<div class="util-signature-mascot">'.\Asset::svg('main', 'friends/oiseau.svg').'</div>';
	$h .= '</div>';

	$t->header = $h;

});

new AdaptativeView('404', function($data, BaseTemplate $t) {

	$t->title = s("La page n'existe pas");

	$h = '<div class="text-center" data-error-page="404">';
		$h .= '<br/><br/>';
		$h .= \main\DesignUi::getErrorTitle(s("La page que vous avez demandée n'existe pas !"));
		$h .= '<h2>'.s("Essayez de revenir à la page précédente pour prendre un autre chemin.").'</h2>';
			$h .= '<div class="util-signature-mascot">'.\Asset::svg('main', 'friends/abeille.svg').'</div>';
		$h .= '<br/><br/>';
	$h .= '</div>';

	$t->header = $h;

	echo $data->error ?? '';

});

new AdaptativeView('refused', function($data, BaseTemplate $t) {

	$t->title = s("Votre demande n'a pas été prise en compte");

	// Un refus sans phrase n'a que son nom technique, qui ne dit rien à la personne
	$messages = array_unique(array_filter(array_column($data->fw->format(), 1)));

	// Un refus seul fait le titre, sauf s'il est écrit en paragraphes, qui ne se lisent pas comme un titre
	$isTitle = (count($messages) === 1 and str_contains(first($messages), '<p>') === FALSE);

	$h = '<div class="error-refused text-center mt-3 mb-3" data-error-page="refused">';
		$h .= \main\DesignUi::getErrorTitle($isTitle ? first($messages) : $t->title);
		if($isTitle === FALSE and $messages) {
			$h .= '<h2>'.implode('<br/>', $messages).'</h2>';
		}
		$h .= '<h2>'.s("Revenez à la page précédente pour continuer.").'</h2>';
			$h .= '<div class="util-signature-mascot">'.\Asset::svg('main', 'friends/abeille.svg').'</div>';
	$h .= '</div>';

	$t->header = $h;

});
?>
