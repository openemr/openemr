/**
 * Clinical decision rule edit pages: required-field marking, validation and save.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
var rule_edit = function( args ) {

    var fn_work = function() {
        // setup required
        $(".req").each( function() {
            var txt = $(this).text();
            txt = "<span class='required'>*</span>" + txt;
            $(this).html( txt );
        });

        if ($(".req").length > 0) {
            $("#required_msg").show();
        }
    }

    var fn_validate = function() {
        String.prototype.trim = function() {
            return this.replace(/^\s+|\s+$/g,"");
        }

        // clear previous validation markings
        $(".field_err_marker").removeClass("field_err_marker");
        $(".field_err_lbl_marker").removeClass("field_err_lbl_marker");

        var success = true;
        $(".req").each( function() {
            var label = $(this);

            // test field
            var fldName = label.attr("data-fld");
            var fld = $("[name='" + fldName + "']");
            if ( fld.length > 0 ) {
                if ( fld.length == 1 ) {
                    // likely dealing with some kind of textbox
                    var val = fld.prop("value");
                    if ( !val || val.trim() == "" ) {
                        fld.addClass("field_err_marker");
                        label.addClass("field_err_lbl_marker");
                        success = false;
                    }
                } else {
                    // likely dealing with a set
                    var fieldSet = fld.serializeArray();
                    if (fieldSet.length == 0) {
                        label.addClass("field_err_lbl_marker");
                        success = false;
                    }
                }
            }

            // test group
            var dataGroup = label.attr("data-grp");
            var grp = $("[data-grp-tgt='" + dataGroup + "']");
            var ct = 0;
            for ( var i = 0; i < grp.length; i++ ) {
                var el = grp[i];
                if ( el.selectedIndex != undefined ) {
                    // its a selectbox
                    if ( el.selectedIndex >= 0 ) {
                        ct++;
                    }
                } else {
                    if ( el.value && el.value.trim() != "" ) {
                        ct++;
                    }
                }
            }
            if ( ct != grp.length ) {
                label.addClass("field_err_lbl_marker");
                grp.addClass("field_err_marker");
                success = false;
            }
        });

        return success;
    }

    // Add the main window's form token, which the rules router requires on every save.
    const fn_add_form_token = function(form) {
        if (form.elements.namedItem('csrf_token_form') !== null) {
            return;
        }
        const token = document.createElement('input');
        token.type = 'hidden';
        token.name = 'csrf_token_form';
        token.value = top.csrf_token_js;
        form.appendChild(token);
    }

    var fn_wire_events = function() {
        $('#frm_submit').on('submit', function() {
            fn_add_form_token(this);
        });
        $('#btn_save').on("click", function() {
           if ( fn_validate() ) {
               top.restoreSession();
               $('#frm_submit').trigger("submit");
           }
        });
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
