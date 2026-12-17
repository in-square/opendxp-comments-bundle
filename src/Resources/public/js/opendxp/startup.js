opendxp.registerNS("opendxp.plugin.insquareComments");

opendxp.plugin.insquareComments = Class.create({
    initialize: function () {
        this.savedStatuses = new WeakMap();

        document.addEventListener(opendxp.events.preMenuBuild, this.addMenuItem.bind(this));
        document.addEventListener(opendxp.events.postOpenObject, this.addReplyButton.bind(this));
        document.addEventListener(opendxp.events.preSaveObject, this.saveStatusChange.bind(this));
        document.addEventListener(opendxp.events.postSaveObject, this.rememberSavedStatus.bind(this));
        document.addEventListener(opendxp.events.opendxpReady, () => {
            const query = new URLSearchParams(window.location.search);
            if (query.get("commentsFolder") === "1" && this.canView()) {
                this.openFolder();
            }
        }, {once: true});
    },

    canView: function () {
        const user = opendxp.globalmanager.get("user");

        return user.isAllowed("objects") && user.isAllowed("insquare_comments_view");
    },

    addMenuItem: function (event) {
        if (!this.canView()) {
            return;
        }

        event.detail.menu.insquareComments = {
            label: t("insquare_comments_folder"),
            iconCls: "opendxp_icon_comments",
            noSubmenus: true,
            handler: () => this.openFolder()
        };
    },

    openFolder: function () {
        this.request("insquare_opendxp_comments_admin_queue", {}, "GET", {}, data => {
            if (data?.success && Number.isSafeInteger(data.folderId) && data.folderId > 0) {
                opendxp.helpers.openObject(data.folderId, "folder");
            } else {
                this.reportFailure(data);
            }
        });
    },

    isComment: function (object) {
        return object?.data?.general?.classId === "insquare_comment";
    },

    addReplyButton: function (event) {
        const {object, type} = event.detail;
        if (type !== "object" || !this.isComment(object) || !object.toolbar || object.insquareCommentsReplyAdded
            || !this.canView() || !opendxp.globalmanager.get("user").isAllowed("insquare_comments_reply")) {
            return;
        }

        object.toolbar.add({
            text: t("insquare_comments_reply"),
            iconCls: "opendxp_icon_comments",
            handler: () => this.openReply(object)
        });
        object.insquareCommentsReplyAdded = true;
    },

    saveStatusChange: function (event) {
        const {object, task} = event.detail;
        if (!this.isComment(object) || ![null, undefined, "version", "publish", "unpublish"].includes(task)) {
            return;
        }

        const field = object.edit?.dataFields?.moderationStatus;
        const status = field?.getValue();
        const savedStatus = this.savedStatuses.get(object) ?? field?.data;
        if (!["pending", "approved", "rejected"].includes(status) || status === savedStatus) {
            return;
        }

        // A native version save on a published object does not update the live record.
        const action = status === "approved" ? "publish" : "unpublish";
        if (task === action) {
            return;
        }

        event.preventDefault();
        if (!object.isAllowed(action)) {
            this.notify("insquare_comments_request_failed", "error");
            return;
        }

        // The native handler clears its save lock after the cancelled event returns.
        Ext.defer(() => object[action](), 1);
    },

    rememberSavedStatus: function (event) {
        const {object, task} = event.detail;
        if (this.isComment(object) && (task === "publish" || task === "unpublish")) {
            const field = object.edit?.dataFields?.moderationStatus;
            if (field) {
                this.savedStatuses.set(object, field.getValue());
            }
        }
    },

    syncPublishedParent: function (object) {
        opendxp.elementservice.setElementPublishedState({
            elementType: "object",
            id: object.id,
            published: true
        });

        if (object.tab?.destroyed) {
            return;
        }

        object.data.general.published = true;
        this.savedStatuses.set(object, "approved");

        const field = object.edit?.dataFields?.moderationStatus;
        if (field) {
            field.data = "approved";
            if (field.component && !field.component.destroyed) {
                field.component.setValue("approved");
                field.component.resetOriginalValue();
                // Include the current status when OpenDXP merges any older editor draft.
                field.component.__opendxp_dirty = true;
            }
        }

        if (object.data.data) {
            object.data.data.moderationStatus = "approved";
        }

        if (object.isAllowed("publish")) {
            object.toolbarButtons.save.hide();
            object.toolbarButtons.publish.show();
        }
        if (object.isAllowed("unpublish")) {
            object.toolbarButtons.unpublish.show();
        }
    },

    openReply: function (object) {
        const commentId = object.id;
        const id = "insquare_comment_reply_" + commentId;
        const existing = Ext.getCmp(id);
        if (existing) {
            existing.toFront();
            return;
        }

        const content = Ext.create("Ext.form.field.TextArea", {
            fieldLabel: t("insquare_comments_reply_content"),
            labelAlign: "top",
            allowBlank: false,
            grow: true,
            growMin: 110,
            growMax: 280
        });

        const dialog = Ext.create("Ext.window.Window", {
            id: id,
            title: t("insquare_comments_reply"),
            modal: true,
            width: Math.min(640, Ext.Element.getViewportWidth() - 40),
            bodyPadding: 16,
            layout: "fit",
            items: [content],
            buttons: [{
                text: t("insquare_comments_publish_reply"),
                iconCls: "opendxp_icon_publish",
                handler: button => {
                    const text = content.getValue().trim();
                    if (!text) {
                        this.notify("insquare_comments_notice_invalid_reply", "error");
                        return;
                    }

                    button.disable();
                    this.request("insquare_opendxp_comments_admin_reply", {commentId}, "POST", {content: text}, data => {
                        if (data?.success) {
                            if (data.parentPublished) {
                                this.syncPublishedParent(object);
                            }
                            this.notify("insquare_comments_reply_published", "success");
                            if (!dialog.destroyed) {
                                dialog.close();
                            }
                            return;
                        }

                        if (!dialog.destroyed) {
                            button.enable();
                        }
                        this.reportFailure(data);
                    });
                }
            }]
        });

        dialog.show();
    },

    request: function (route, routeParams, method, params, callback) {
        Ext.Ajax.request({
            url: Routing.generate(route, routeParams),
            method,
            params,
            // Ext.Ajax already sends the global OpenDXP CSRF header.
            headers: {Accept: "application/json"},
            ignoreErrors: true,
            success: response => callback(Ext.decode(response.responseText, true)),
            failure: response => callback(Ext.decode(response.responseText, true))
        });
    },

    reportFailure: function (data) {
        const notices = {
            invalid_reply: "insquare_comments_notice_invalid_reply",
            parent_not_public: "insquare_comments_parent_not_public",
            folder_not_found: "insquare_comments_folder_not_found"
        };
        this.notify(Object.hasOwn(notices, data?.notice) ? notices[data.notice] : "insquare_comments_request_failed", "error");
    },

    notify: function (key, type) {
        opendxp.helpers.showNotification(t(type), t(key), type);
    }
});

new opendxp.plugin.insquareComments();
