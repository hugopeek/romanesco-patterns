[[If?
    &subject=`[[+content]]`
    &operator=`isnumeric`
    &then=`[[~[[+content]]]]`
    &else=`[[+content]]`
    &toPlaceholder=`link.[[+idx]]`
]]
<a href="[[+link.[[+idx]]]]">
    <div class="ui [[+notification_size]] [[setBackground? &background=`[[+notification_background]]`]] nag">
        <span class="title">
            [[+longtitle]]
        </span>
        [[+introtext:notempty=`
        <span class="text">
            [[+introtext:stripTags=`<span>,<strong>,<em>,<del>`]]
        </span>
        `]]
        <i class="close icon"></i>
    </div>
</a>