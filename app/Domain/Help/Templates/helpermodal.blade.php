@if($isFirstLogin === true)
<script>
    jQuery(document).ready(function () {
        leantime.helperController.firstLoginModal();
    });
</script>
@endif
