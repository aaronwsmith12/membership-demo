<?php get_header(); ?>
<section class="hero">
	<div>
		<h1>Your print jobs, files and answers in one place</h1>
		<p>A yearly membership for small businesses that print often. Send artwork safely, see where each job is, and ask questions any time.</p>
		<a class="button" href="<?php echo esc_url( home_url( '/join/' ) ); ?>">Join the club</a>
	</div>
	<svg class="proof" viewBox="0 0 320 260" role="img" aria-label="A print proof with crop marks and color bars">
		<rect x="40" y="30" width="240" height="180" fill="#fff" stroke="#d5dadd"/>
		<g stroke="#14191c" stroke-width="1.5"><path d="M40 4v16M14 30h16M280 4v16M290 30h16M40 220v16M14 210h16M280 220v16M290 210h16"/></g>
		<g style="mix-blend-mode:multiply"><circle cx="135" cy="105" r="48" fill="#00a6d1"/><circle cx="185" cy="105" r="48" fill="#e6007e"/><circle cx="160" cy="145" r="48" fill="#ffd400"/></g>
		<g><rect x="110" y="236" width="25" height="12" fill="#00a6d1"/><rect x="135" y="236" width="25" height="12" fill="#e6007e"/><rect x="160" y="236" width="25" height="12" fill="#ffd400"/><rect x="185" y="236" width="25" height="12" fill="#14191c"/></g>
	</svg>
</section>
<section class="offer">
	<div>
		<h2>What members get</h2>
		<ul>
			<li>Private file sharing with the studio, up to 200 MB a file</li>
			<li>Job status you can check yourself</li>
			<li>Member guides on artwork, paper and turnaround</li>
			<li>An AI chat that answers from those guides</li>
		</ul>
	</div>
	<div>
		<h2>One plan</h2>
		<p class="price">$240 a year</p>
		<p>Covers up to 5 people on your team. Cancel any time and keep access until the year ends.</p>
		<a class="button" href="<?php echo esc_url( home_url( '/join/' ) ); ?>">Create an account</a>
	</div>
</section>
<?php get_footer(); ?>
