<?php
global $wpdb;
// Only for a disposable staging fixture with no prior guard.
if (wp_get_environment_type()!=='staging' || !getenv('TEST_ARCHIVE')) throw new RuntimeException('Fixture required');
update_option('cc_rollback_test','original');
$marker=WP_CONTENT_DIR.'/uploads/cc-marker.txt';
file_put_contents($marker,'original');
add_filter('query',function($sql){
    if(str_starts_with($sql,'SELECT option_value FROM `wp_options` WHERE option_name=\'stylesheet\'')) return "SELECT 'missing-test-theme'";
    return $sql;
});
try{
    ClientClone\transfer('temporary-test-password',getenv('TEST_ARCHIVE'));
    throw new RuntimeException('Expected failed verification');
}catch(RuntimeException $e){
    if(!str_contains($e->getMessage(),'Changes reverted')) throw $e;
}
if($wpdb->get_var("SELECT option_value FROM wp_options WHERE option_name='cc_rollback_test'")!=='original'
    || file_get_contents($marker)!=='original' || file_exists(WPMU_PLUGIN_DIR.'/client-clone-staging.php')) throw new RuntimeException('Rollback failed');
echo "Rollback verified\n";
