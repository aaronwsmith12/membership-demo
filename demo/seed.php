<?php
// Fills a new local site with the made-up business. Runs on every start, but only does anything the first time.
// These logins exist only on the local demo site.

require '/wordpress/wp-load.php';

if ( get_option( 'cp_demo_seeded' ) ) {
	return;
}
define( 'CP_DEMO_PASSWORD', 'proofmark-demo-1' );

cp_activate();

// Settings and pages.
update_option( 'blogname', 'Proofmark Print Club' );
update_option( 'blogdescription', 'A made-up print shop membership' );
update_option( 'timezone_string', 'America/Denver' );
foreach ( get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'any', 'numberposts' => -1 ) ) as $post ) {
	wp_delete_post( $post->ID, true );
}

function cp_seed_page( $slug, $title, $content, $parent = 0 ) {
	return wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => $slug, 'post_title' => $title, 'post_content' => $content, 'post_parent' => $parent ) );
}
$home = cp_seed_page( 'home', 'Home', '' );
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $home );
cp_seed_page( 'join', 'Join', '[client_portal_join]' );
cp_seed_page( 'login', 'Log in', '[client_portal_login]' );
$portal = cp_seed_page( 'portal', 'Client portal', '[client_portal]' );
foreach ( cp_views() as $view => $label ) {
	if ( 'home' !== $view ) {
		cp_seed_page( $view, $label, '[client_portal view="' . $view . '"]', $portal );
	}
}

// Guides. The last one isn't approved for the chat, to show the difference.
$guides = array(
	array( 'Preparing artwork for print', 'Send artwork as a PDF with 3 mm of bleed on every side. Keep text at least 5 mm inside the trim edge. Images should be 300 DPI at final size. Convert colors to CMYK before exporting, because bright RGB blues and greens print duller than they look on screen.', 1 ),
	array( 'Turnaround times', 'Business cards and flyers are ready in 3 working days after you approve the proof. Booklets take 6 working days. Large signs take 8 working days. Rush jobs are possible for flyers only and are ready the next working day if the proof is approved before 11 AM.', 1 ),
	array( 'Choosing paper', 'Use 350 gsm silk for business cards, 130 gsm gloss for flyers, and 100 gsm uncoated for letterheads people will write on. Recycled stock is available in 120 gsm and 300 gsm. Ask for a free sample pack before a large order.', 1 ),
	array( 'Proofs and reprints', 'Every job gets a PDF proof. Printing starts only after you approve it. If we make a mistake, we reprint for free. If a mistake was in the approved proof, the reprint is half price. Tell us within 10 days of delivery.', 1 ),
	array( 'Member discounts for 2027', 'Draft member pricing for next year: 12 percent off booklets and 8 percent off signs. Not final, so please check with the studio before quoting it.', 0 ),
);
foreach ( $guides as $guide ) {
	$id = wp_insert_post( array( 'post_type' => 'cp_guide', 'post_status' => 'publish', 'post_title' => $guide[0], 'post_content' => $guide[1], 'post_excerpt' => wp_trim_words( $guide[1], 14, '...' ) ) );
	update_post_meta( $id, '_cp_chat_approved', (string) $guide[2] );
}

// Clients.
function cp_seed_user( $name, $email ) {
	$id = cp_create_client( $name, $email, CP_DEMO_PASSWORD );
	if ( is_wp_error( $id ) ) {
		throw new Exception( $id->get_error_message() );
	}
	return $id;
}
function cp_seed_team( $name, $owner_id, $status, $period_end ) {
	global $wpdb;
	$team_id = cp_create_team( $name, $owner_id );
	$wpdb->update( cp_table( 'teams' ), array( 'customer_id' => 'cus_demo_' . $team_id, 'subscription_id' => 'sub_demo_' . $team_id, 'status' => $status, 'period_end' => $period_end ), array( 'id' => $team_id ) );
	return $team_id;
}
function cp_seed_file( $team_id, $user_id, $name, $contents, $note, $status, $from_studio = 0 ) {
	global $wpdb;
	$stored = bin2hex( random_bytes( 32 ) );
	file_put_contents( cp_private_dir() . '/' . $stored, $contents );
	$wpdb->insert( cp_table( 'files' ), array( 'team_id' => $team_id, 'user_id' => $user_id, 'name' => $name, 'stored_name' => $stored, 'size' => strlen( $contents ), 'note' => $note, 'from_studio' => $from_studio, 'status' => $status, 'created_at' => time() - wp_rand( 1, 6 ) * DAY_IN_SECONDS ) );
}
// A tiny one-page PDF. Viewers rebuild its missing index.
function cp_seed_pdf( $text ) {
	$stream = "BT /F1 18 Tf 40 140 Td ($text) Tj ET";
	return "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 400 200]/Contents 4 0 R/Resources<</Font<</F1 5 0 R>>>>>>endobj\n4 0 obj<</Length " . strlen( $stream ) . ">>stream\n$stream\nendstream endobj\n5 0 obj<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
}

$studio = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID;
$maya   = cp_seed_user( 'Maya Alder', 'maya@aldercafe.example' );
$theo   = cp_seed_user( 'Theo Park', 'theo@aldercafe.example' );
$priya  = cp_seed_user( 'Priya Birch', 'priya@birchbooks.example' );
$sam    = cp_seed_user( 'Sam Cedar', 'sam@cedarcycles.example' );

$alder = cp_seed_team( 'Alder Cafe', $maya, 'active', time() + 200 * DAY_IN_SECONDS );
$birch = cp_seed_team( 'Birch Books', $priya, 'active', time() + 90 * DAY_IN_SECONDS );
$cedar = cp_seed_team( 'Cedar Cycles', $sam, 'canceled', time() - 10 * DAY_IN_SECONDS );
$wpdb->insert( cp_table( 'members' ), array( 'user_id' => $theo, 'team_id' => $alder, 'role' => 'member' ) );

cp_seed_file( $alder, $maya, 'summer-menu.pdf', cp_seed_pdf( 'Alder Cafe summer menu' ), '200 copies, A5, 130 gsm gloss.', 'in_progress' );
cp_seed_file( $alder, $studio, 'summer-menu-proof.pdf', cp_seed_pdf( 'Proof: summer menu' ), 'Please approve by Friday.', 'done', 1 );
cp_seed_file( $birch, $priya, 'bookmark-artwork.pdf', cp_seed_pdf( 'Birch Books bookmark' ), '500 copies, both sides.', 'received' );
cp_seed_file( $cedar, $sam, 'shop-sign.pdf', cp_seed_pdf( 'Cedar Cycles sign' ), 'Outdoor sign, 1200 x 600 mm.', 'done' );

update_option( 'cp_demo_seeded', 1 );
flush_rewrite_rules();
