jQuery(function ($) {
    var mediaUploader;
    var labels = window.intastellarMediaUploader || { title: "Choose Logo", button: "Choose Logo" };

    function setLogo(url) {
        $("#intastellarCustomIcon_id").val(url);
        $("#intastellarCustomIconPreview").attr("src", url).prop("hidden", !url);
        $("#intastellarBrandingPreviewPlaceholder").prop("hidden", !!url);
        $("#intastellarCustomIconRemove").prop("hidden", !url);
    }

    $("#intastellarCustomIconButton").on("click", function (e) {
        e.preventDefault();

        if (mediaUploader) {
            mediaUploader.open();
            return;
        }

        mediaUploader = wp.media({
            title: labels.title,
            button: {
                text: labels.button
            },
            library: {
                type: "image"
            },
            multiple: false
        });

        mediaUploader.on("select", function () {
            var attachment = mediaUploader.state().get("selection").first().toJSON();
            setLogo(attachment.url);
        });

        mediaUploader.open();
    });

    $("#intastellarCustomIconRemove").on("click", function (e) {
        e.preventDefault();
        setLogo("");
    });
});
