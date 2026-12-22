{{--
    The comment form for a comments list that an item window renders inside its own form
    (comments::submodules.generalComment with 'insideItemForm' => true). Print it after the
    item's </form>: the comment fields join it through their form attribute, so posting a
    comment sends only the comment, and saving the item never sends the comment fields.
    Same action and id as the form generalComment prints on its own.
--}}
<form method="post" accept-charset="utf-8" action="{{ CURRENT_URL }}" id="commentForm-{{ md5(CURRENT_URL) }}" class="formModal"></form>
