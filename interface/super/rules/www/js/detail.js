/**
 * Clinical decision rule detail page: edit and delete links.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
var rule_detail = function( args ) {

    var editable = args.editable;

    var fn_create_row = function( rowData ) {
        var clone = $('.rule_row.template').clone().removeClass('template');
        var anchor = clone.find('.rule_title a');
            anchor.text( rowData.title );
            anchor.attr('href', anchor.attr('href') + "&id=" + rowData.id);

            anchor = clone.find('.rule_type a');
            anchor.text( rowData.type );
            anchor.attr('href', anchor.attr('href') + "&id=" + rowData.id);
        $('.rule_container').append(clone);
        clone.show();
    }

    var fn_work = function( sort ) {
        if ( !editable ) {
            $(".action_link").hide();
            $(".left_col").hide();
        }
    }

    // A delete changes the rule, so send it as a POST carrying the main window's form token.
    const fn_post_link = function(event) {
        event.preventDefault();
        const form = document.createElement('form');
        form.method = 'post';
        form.action = this.href;
        const token = document.createElement('input');
        token.type = 'hidden';
        token.name = 'csrf_token_form';
        token.value = top.csrf_token_js;
        form.appendChild(token);
        document.body.appendChild(form);
        form.submit();
    }

    var fn_wire_events = function() {
        $('a.post_link').on('click', fn_post_link);
    }

    return {
            init: function() {
                $(function () {
                    fn_wire_events();
                    fn_work();
                });
            }
    };

}
