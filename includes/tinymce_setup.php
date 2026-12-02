<?php
// Enhanced TinyMCE Initialization Script
// Replaces the legacy CKEditor integration
?>
<!-- Load TinyMCE from the cloud -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/5.10.7/tinymce.min.js"></script>
<script>
window.questionEditMode = false;
window.questionEditDirtyFields = new Set();
window.questionEditOriginalFields = {};

document.addEventListener('DOMContentLoaded', function() {
    tinymce.init({
        selector: '#passage_content, #question_text, #option_a, #option_b, #option_c, #option_d, #option_e, #option_f, textarea[data-cke-auto-init]',
        // Keep tables editable without TinyMCE flattening matrix and other
        // imported question layouts when an editor field is saved.
        plugins: 'image table lists paste code',
        toolbar: 'bold italic | bullist numlist | table | image | code',
        extended_valid_elements: 'table[style|class|border|cellpadding|cellspacing|width],thead[style|class],tbody[style|class],tfoot[style|class],tr[style|class],th[style|class|colspan|rowspan|width|height|align|valign],td[style|class|colspan|rowspan|width|height|align|valign],span[style|class],div[style|class],math[xmlns|display|class|style],mrow[dir|mathvariant|mathsize|mathcolor|mathbackground|displaystyle|scriptlevel|class|style],mi[dir|mathvariant|mathsize|mathcolor|mathbackground|class|style],mn[dir|mathvariant|mathsize|mathcolor|mathbackground|class|style],mo[dir|mathvariant|mathsize|mathcolor|mathbackground|form|fence|separator|stretchy|symmetric|largeop|movablelimits|lspace|rspace|class|style],mtext[dir|mathvariant|mathsize|mathcolor|mathbackground|class|style],ms[dir|mathvariant|mathsize|mathcolor|mathbackground|lquote|rquote|class|style],mspace[width|height|depth|linebreak|class|style],mfrac[linethickness|bevelled|class|style],msqrt[class|style],mroot[class|style],msup[class|style],msub[class|style],msubsup[class|style],munderover[accent|accentunder|class|style],munder[accentunder|class|style],mover[accent|class|style],mmultiscripts[class|style],mtable[align|rowalign|columnalign|groupalign|alignmentscope|columnwidth|width|rowspacing|columnspacing|columnlines|rowlines|frame|framespacing|equalrows|equalcolumns|displaystyle|side|minlabelspacing|class|style],mtr[rowalign|columnalign|groupalign|class|style],mtd[rowspan|columnspan|rowalign|columnalign|groupalign|class|style],mfenced[open|close|separators|class|style],menclose[notation|class|style],mstyle[displaystyle|scriptlevel|mathvariant|mathsize|mathcolor|mathbackground|class|style],mpadded[width|height|depth|lspace|voffset|class|style],mphantom[class|style],merror[class|style],annotation[encoding|class|style],semantics[class|style],maction[actiontype|selection|class|style],maligngroup[groupalign|class|style],malignmark[edge|class|style],mprescripts[class|style],none[class|style]',
        valid_styles: {
            '*': 'color,background-color,border,border-top,border-right,border-bottom,border-left,border-collapse,border-spacing,padding,padding-top,padding-right,padding-bottom,padding-left,width,height,text-align,vertical-align,font-size,font-weight,font-style,text-decoration'
        },
        images_upload_url: '../upload_image.php',
        setup: function (editor) {
            // These represent teacher edits. Do not use TinyMCE's generic
            // change event here because initialization and setContent also
            // fire it when the edit form is populated programmatically.
            ['input', 'ExecCommand', 'Paste', 'Undo', 'Redo'].forEach(function(eventName) {
                editor.on(eventName, function() {
                    if (window.questionEditMode) window.questionEditDirtyFields.add(editor.id);
                });
            });
            editor.on('change', function () {
                editor.save();
            });
        }
    });
});
</script>
