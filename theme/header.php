<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="skip" href="#main">Skip to content</a>
<div class="demo-bar">Demo site for a made-up business. No real payments.</div>
<header class="site-head">
	<div class="wrap-page">
		<a class="brand" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php echo proofmark_mark( 28 ); ?><?php bloginfo( 'name' ); ?></a>
		<nav class="site-nav" aria-label="Main">
			<?php if ( is_user_logged_in() ) : ?>
				<a href="<?php echo esc_url( home_url( '/portal/' ) ); ?>">Portal</a>
				<a href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>">Log out</a>
			<?php else : ?>
				<a href="<?php echo esc_url( home_url( '/join/' ) ); ?>">Join</a>
				<a href="<?php echo esc_url( home_url( '/login/' ) ); ?>">Log in</a>
			<?php endif; ?>
		</nav>
	</div>
</header>
<main id="main">
	<div class="wrap-page">
