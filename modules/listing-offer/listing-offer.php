<?php
/**
 * Listing Offer Module
 *
 * The Featured Placement offer on the thank-you page, right above the footer, for trainers who
 * just sent the free Get Listed form. Forms 3, 5, 7 and 8 share that page, so only Fluent Form 7
 * adds ?from=get-listed to its redirect and the band shows for nobody else.
 *
 * Clicks record as internal_click with placement "get-listed-offer".
 *
 * @package Directory_Helpers
 * @subpackage Listing_Offer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class DH_Listing_Offer {

    const PAGE = 'thank-you-message-received';

    public function __construct() {
        add_action( 'bricks_before_footer', array( $this, 'render' ) );
    }

    public function render() {
        if ( ! is_page( self::PAGE ) || 'get-listed' !== ( $_GET['from'] ?? '' ) ) {
            return;
        }
        ?>
<style><?php echo file_get_contents( __DIR__ . '/listing-offer.css' ); ?></style>
<section class="dh-lo" aria-labelledby="dh-lo-title">
  <div class="dh-lo__wrap">
    <div class="dh-lo__said">
      <h2 class="dh-lo__title" id="dh-lo-title"><span>Your listing is coming.</span> <span>Put it on top.</span></h2>
      <p class="dh-lo__sub">Featured Placement is the paid top spot on your city page, above the free listings, where dog owners start looking.</p>
      <div class="dh-lo__go">
        <a class="dh-lo__btn" href="<?php echo esc_url( home_url( '/grow-your-business/' ) ); ?>" data-gd-track="get-listed-offer">Put Me on Top</a>
        <p class="dh-lo__price"><span>From $19 a month.</span> <span>No setup fee. Cancel any time.</span></p>
      </div>
    </div>
    <div class="dh-lo__page" aria-hidden="true">
      <p class="dh-lo__bar">Dog Trainers in Your City</p>
      <p class="dh-lo__label dh-lo__label--top">Featured Dog Trainers</p>
      <div class="dh-lo__row dh-lo__row--you"><i></i><b>Your business here</b></div>
      <p class="dh-lo__label">All Dog Trainers</p>
      <div class="dh-lo__row"><i></i><s style="width:58%"></s></div>
      <div class="dh-lo__row"><i></i><s style="width:72%"></s></div>
      <div class="dh-lo__row"><i></i><s style="width:49%"></s></div>
    </div>
  </div>
</section>
        <?php
    }
}
