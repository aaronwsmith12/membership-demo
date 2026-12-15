<?php get_header(); ?>
<?php if ( ! have_posts() ) : ?>
	<h1 class="page-title">Page not found</h1>
	<p><a href="<?php echo esc_url( home_url( '/' ) ); ?>">Go to the home page</a></p>
<?php endif; ?>
<?php while ( have_posts() ) : the_post(); ?>
	<h1 class="page-title"><?php the_title(); ?></h1>
	<?php the_content(); ?>
<?php endwhile; ?>
<?php get_footer(); ?>
