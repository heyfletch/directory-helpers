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
      <p class="dh-lo__free"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><circle cx="12" cy="12" r="12" fill="#0b7545"/><path d="M6.5 12.5l3.6 3.6 7.4-7.8" fill="none" stroke="#fff" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>Your free listing is on its way.</p>
      <h2 class="dh-lo__title" id="dh-lo-title"><span>Add the top spot.</span> <span>Get seen first.</span></h2>
      <p class="dh-lo__sub">Featured Placement is an optional paid top spot on your city page, above the free listings, where dog owners start looking.</p>
      <div class="dh-lo__go">
        <a class="dh-lo__btn" href="<?php echo esc_url( home_url( '/grow-your-business/' ) ); ?>" data-gd-track="get-listed-offer">See the Top Spot</a>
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
