<?php
class AdminTemplate extends BaseTemplate {

	/**
	 * `night` fait suivre à la page le réglage sombre de l'appareil (`admin-night.css`, `MainAdmin`) : une vue qui doit rester
	 * de jour pose `base admin`.
	 */
	public string $template = 'base admin night ';

	protected function getLogo(): string {

		$h = '<a href="'.Lime::getUrl().'">';
			$h .= \Asset::svg('main', 'svg/logo-otf.svg');
			$h .= '<span>'.s('{siteName}').'</span>';
			$h .= '<span class="admin-brand-place">'.s("Administration").'</span>';
		$h .= '</a>';

		return $h;

	}

	protected function getUserMenuClass(): string {
		return 'admin-account-menu';
	}

	/**
	 * Le trèfle vert de l'administration sur un carré de la couleur de son bandeau, qui distingue son onglet du rond du
	 * logiciel et de la bulle de la communauté. Les PNG se rendent du SVG `favicon-admin.svg` à 512 px ; celui de la dev
	 * porte un carré orange et un trèfle blanc, comme `favicon-dev.png`.
	 */
	#[\Override]
	protected function getFavicon(bool $dev): string {
		return \Asset::getPath('main', $dev ? 'favicon-admin-dev.png' : 'favicon-admin.png', 'image');
	}

	protected function getFooter() {
		return '';
	}

}
?>
