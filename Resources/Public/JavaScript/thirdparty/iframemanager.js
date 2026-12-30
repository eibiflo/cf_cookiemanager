/*!
 * iframemanager v1.1.0
 * Author Orest Bida
 * Released under the MIT License
 * Modified by Codingfreaks for Typo3 CMS integration
 */
(function () {
    'use strict';

    /**
     * @typedef {Object} IframeObj
     * @property {string} _id
     * @property {string} _title
     * @property {string} _thumbnail
     * @property {string} _params
     * @property {boolean} _thumbnailPreload
     * @property {boolean} _autoscale
     * @property {HTMLDivElement} _div
     * @property {HTMLIFrameElement} _iframe
     * @property {HTMLDivElement} _backgroundDiv
     * @property {boolean} _hasIframe
     * @property {boolean} _hasNotice
     * @property {boolean} _showNotice
     * @property {Object.<string, string>} _iframeAttributes
     */

    /**
     * @typedef {HTMLIFrameElement} IframeProp
     */

    /**
     * @typedef {Object} CookieStructure
     * @property {string} name
     * @property {string} path
     * @property {string} domain
     * @property {string} sameSite
     */

    /**
     * @typedef {Object} Language
     * @property {string} notice
     * @property {string} loadBtn
     * @property {string} loadAllBtn
     */

    /**
     * @typedef {Object} Service
     * @property {string} embedUrl
     * @property {IframeProp} [iframe]
     * @property {CookieStructure} cookie
     * @property {Language} languages
     * @property {Function} [onAccept]
     * @property {Function} [onReject]
     */

    var

        /**
         * @type {Object.<string, IframeObj[]>}
         */
        iframeDivs = {},

        /**
         * @type {string[]}
         */
        preconnects = [],

        /**
         * @type {string[]}
         */
        preloads = [],

        stopObserver = false,
        currLang = '',

        /**
         * @type {Object.<string, Service>}
         */
        services = null,

        /**
         * @type {string[]}
         */
        serviceNames = [],

        doc = document,

        /**
         * Prevent direct use of the following
         * props. in the `iframe` element to avoid
         * potential issues
         */
        disallowedProps = ['onload', 'onerror', 'src'];

    /**
     * @param {HTMLDivElement} div
     * @returns {IframeObj}
     */
    function getVideoProp(div) {

        var dataset = div.dataset;
        var attrs = {};

        /**
         * Get all "data-iframe-* attributes
         */
        for (var prop in dataset) {
            if (prop.lastIndexOf('iframe') === 0) {
                attrs[prop.slice(6).toLowerCase()] = dataset[prop];
            }
        }

        return {
            _id: dataset.id,
            _title: dataset.title,
            _thumbnail: dataset.thumbnail,
            _params: dataset.params,
            _thumbnailPreload: 'thumbnailpreload' in dataset,
            _autoscale: 'autoscale' in dataset,
            _div: div,
            _backgroundDiv: null,
            _hasIframe: false,
            _hasNotice: false,
            _showNotice: true,
            _iframeAttributes: attrs
        };
    };

    /**
     * Lazy load all thumbnails of the iframes relative to specified service
     * @param {string} serviceName
     * @param {string} thumbnailUrl
     */
    function lazyLoadThumnails(serviceName, thumbnailUrl) {

        var videos = iframeDivs[serviceName];
        if ("IntersectionObserver" in window) {
            var thumbnailObserver = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) {
                         let thumbUrl = thumbnailUrl;
                         // true index of the video in the array relative to current service
                         if (typeof thumbUrl === 'string') {
                            const videoUrl = videos[entry.target.dataset.index]._id;
                            if(typeof videoUrl !== 'undefined' && videoUrl !== undefined) {
                                const params = `cf_width=${entry.boundingClientRect.width}&cf_height=${entry.boundingClientRect.height}`;
                                const encodedParams = params;
                                thumbUrl = thumbUrl.replace('##CF-BUILDTHUMBNAIL##', btoa(videoUrl.includes('?') ? `${videoUrl}&${encodedParams}` : `${videoUrl}?${encodedParams}`));
                            }
                         }
                         loadThumbnail(thumbUrl, videos[entry.target.dataset.index]);
                         thumbnailObserver.unobserve(entry.target);
                    }
                });
            });

            videos.forEach(function (video) {
                thumbnailObserver.observe(video._div);
            });
        } else {
            // Fallback for old browsers
            for (var i = 0; i < videos.length; i++) {
                loadThumbnail(thumbnailUrl, videos[i]);
            }
        }
    };


    // Function to fetch image and return a promise
    function fetchImage(url) {
        return fetch(url)
            .then(response => response.blob())
            .then(blob => URL.createObjectURL(blob));
    }


    /**
     * Set image as background
     * @param {string} url
     * @param {IframeObj} video
     */
    function loadThumbnail(url, video) {
        //ADDED BY CodingFreaks &&  video._thumbnail.length >= 1
        // Set custom thumbnail if provided
        if (typeof video._thumbnail === 'string' && video._thumbnail.length >= 1) {
            video._thumbnailPreload && preloadThumbnail(video._thumbnail);
            video._thumbnail !== '' &&  loadBackgroundImage(video._thumbnail,video);
        } else {
            if (typeof url === "function") {
                url(video._id, function (src) {
                    preconnect(src);
                    video._thumbnailPreload && preloadThumbnail(src);
                    loadBackgroundImage(src,video);
                });

            } else if (typeof url === 'string') {
                var src = url.replace('{data-id}', video._id);
                preconnect(src);
                video._thumbnailPreload && preloadThumbnail(src);
                fetchImage(src).then(imageUrl => loadBackgroundImage(imageUrl, video));
            }
        }

        async function loadBackgroundImage(src, video) {
            video._backgroundDiv.style.backgroundImage = "url('" + src + "')";

            const img = new Image();
            img.src = src;

            await new Promise((resolve, reject) => {
                img.onload = resolve;
                img.onerror = reject;
            });

            video._backgroundDiv.classList.add('loaded');
        }
    };


    /**
     * Helper function which creates an HTMLElement object based on 'type' and returns it.
     * @param {string} type
     * @returns {HTMLElement}
     */
    var _createNode = function (type) {
        var el = document.createElement(type);
        if (type === 'button') {
            el.setAttribute('type', type);
        }
        return el;
    }


    /**
     * Create iframe and append it into the specified div
     * @param {IframeObj} video
     * @param {Service} service
     */
    function createIframe(video, service) {

        // Create iframe only if doesn't alredy have one
        if (video._hasIframe)
            return;

        video._hasIframe = true;

        if (typeof service.onAccept === 'function') {

            // Let the onAccept method create the iframe
            service.onAccept(video._div, function (iframe) {
                //console.log("iframe_created!", iframe);
                video._iframe = iframe;
                video._hasIframe = true;
                video._div.classList.add('c-h-b');

                // if(video._autoscale){
                //     var t;
                //     video._div.style.minHeight = iframe.style.height;
                //     window.addEventListener('resize', function(){
                //         clearTimeout(t);
                //         t = setTimeout(function(){
                //             video._div.style.minHeight = iframe.style.height;
                //         }, 200);
                //     }, {passive: true});
                // }

            });

            return;
        }

        video._iframe = createNode('iframe');
        var iframeParams = video._params || (service.iframe && service.iframe.params);

        // Replace data-id with valid resource id
        var embedUrl = service.embedUrl || '';




        /** CF HOOK START */

        var scripts = document.querySelectorAll('script[data-service]');

        var _loadScripts = function (scripts, index) {
            if (index < scripts.length) {

                var curr_script = scripts[index];
                //var curr_script_category = curr_script.getAttribute("script[data-service]");
                var curr_script_category = curr_script.getAttribute("data-service");

                if(cc.allowedCategory(curr_script_category) !== false){
                    console.log(curr_script_category);
                    return;
                }

                if(service.cookie.name !== curr_script_category){
                    return;
                }


                //     if(_inArray(accepted_categories, curr_script_category) > -1){

                curr_script.type = 'text/javascript';
                curr_script.removeAttribute("script[data-service]");

                // get current script data-src
                var src = curr_script.getAttribute('data-src');

                // some scripts (like ga) might throw warning if data-src is present
                src && curr_script.removeAttribute('data-src');

                // create fresh script (with the same code)
                var fresh_script = _createNode('script');
                fresh_script.textContent = curr_script.innerHTML;

                // Copy attributes over to the new "revived" script
                (function (destination, source) {
                    var attributes = source.attributes;
                    var len = attributes.length;
                    for (var i = 0; i < len; i++) {
                        var attr_name = attributes[i].nodeName;
                        destination.setAttribute(attr_name, source[attr_name] || source.getAttribute(attr_name));
                    }
                })(fresh_script, curr_script);

                // set src (if data-src found)
                src ? (fresh_script.src = src) : (src = curr_script.src);

                // if script has "src" attribute
                // try loading it sequentially
                if (src) {
                    // load script sequentially => the next script will not be loaded
                    // until the current's script onload event triggers
                    if (fresh_script.readyState) {  // only required for IE <9
                        fresh_script.onreadystatechange = function () {
                            if (fresh_script.readyState === "loaded" || fresh_script.readyState === "complete") {
                                fresh_script.onreadystatechange = null;
                                _loadScripts(scripts, ++index);
                            }
                        };
                    } else {  // others
                        fresh_script.onload = function () {
                            fresh_script.onload = null;
                            _loadScripts(scripts, ++index);
                        };
                    }
                }

                // Replace current "sleeping" script with the new "revived" one
                curr_script.parentNode.replaceChild(fresh_script, curr_script);


                if (src) return;
            }

            if (index < scripts.length) {
                _loadScripts(scripts, ++index);
            }
        }
        //}

        _loadScripts(scripts, 0);
       /** CF HOOK END */


        if (typeof embedUrl === "function") {
            embedUrl(video._id, function (src) {

            });
        } else if (typeof embedUrl === 'string') {

            var src = embedUrl.replace('{data-id}', video._id);
            video._title && (video._iframe.title = video._title);
            //Can be undefined if the service doesn't use a Iframe, like leaflet only uses Script tags so we dont need a iframe for that
            if( src === 'undefined'){
                return false;
            }

            // Add parameters to src
            if (iframeParams) {
                if (iframeParams.substring(0, 3) === 'ap:') {
                    src += iframeParams.substring(3);
                } else {
                    src += '?' + iframeParams;
                }
            }


            var iframeProps = service.iframe;

            // When iframe is loaded => hide background image
            video._iframe.onload = function () {
                video._div.classList.add('c-h-b');
                video._iframe.onload = undefined;

                iframeProps
                && typeof iframeProps.onload === 'function'
                && iframeProps.onload(video._id, video._iframe);
            };

            /**
             * Add global internal attributes
             */
            for (var key in iframeProps) {
                setAttribute(video._iframe, key, iframeProps[key])
            }

            /**
             * Add all data-attr-* attributes (iframe specific)
             */
            for (var attr in video._iframeAttributes) {
                setAttribute(video._iframe, attr, video._iframeAttributes[attr])
            }

            video._iframe.src = src;

            appendChild(video._div, video._iframe);

        }


    };

    /**
     * @param {HTMLElement} el
     * @param {string} attrKey
     * @param {string} attrValue
     */
    function setAttribute(el, attrKey, attrValue) {
        if (!disallowedProps.includes(attrKey))
            el.setAttribute(attrKey, attrValue);
    }

    /**
     * Remove iframe HTMLElement from div
     * @param {IframeObj} video
     */
    var removeIframe = function (video) {
        if(video._div.innerHTML.length >= 1 ){
            if(video._div.id !== ""){
                var divs = video._div.querySelectorAll("#"+video._div.id+" > div");
                // for each iframe
                for (let i = 0; i < divs.length; i++) {
                    if(divs[i].classList.contains("c-nt") === true || divs[i].classList.contains("c-bg") || divs[i].classList.contains("c-ld")){
                        divs[i].parentNode.classList = [];
                        continue;
                    }
                    divs[i].style.display = "none";
                }
            }
        }

        //Check if iframe is already removed if not remove it from the dom
        var selection = video._iframe.parentNode.querySelector("iframe") !== null;
        if (selection) {
            video._iframe.parentNode.querySelector("iframe").remove()
        }

        video._hasIframe = false;
    };

    /**
     * Remove necessary classes to hide notice
     * @param {IframeObj} video
     */
    function hideNotice(video) {
        video._div.classList.add('c-h-n');
        video._showNotice = false;
    };

    /**
     * Add necessary classes to show notice
     * @param {IframeObj} video
     */
    var showNotice = function (video) {
        video._div.classList.remove('c-h-n', 'c-h-b');
        video._showNotice = true;
    };

    /**
     * Get cookie by name
     * @param {String} a cookie name
     * @returns {String} cookie value
     */
    var getCookie = function (a) {
        return (a = doc.cookie.match("(^|;)\\s*" + a + "\\s*=\\s*([^;]+)")) ? a.pop() : '';
    };

    /**
     * Delete cookie by name & path
     * @param {Array} cookies
     * @param {String} custom_path
     */
    var eraseCookie = function (cookie) {
        var path = cookie.path || '/';
        var domain = cookie.domain || location.hostname;
        var expires = 'Expires=Thu, 01 Jan 1970 00:00:01 GMT;';

        doc.cookie = cookie.name + '=; Path=' + path + '; Domain=' + domain + '; ' + expires;
    };

    /**
     * Get all prop. keys defined inside object
     * @param {Object} obj
     */
    var getKeys = function (obj) {
        return Object.keys(obj);
    };

    /**
     * Add link rel="preconnect"
     * @param {String} _url
     */
    var preconnect = function (_url) {
        var url = _url.split('://');
        var protocol = url[0];

        // if valid protocol
        if (
            protocol === 'http' ||
            protocol === 'https'
        ) {
            var domain = (url[1] && url[1].split('/')[0]) || false;

            // if not current domain
            if (domain && domain !== location.hostname) {
                if (preconnects.indexOf(domain) === -1) {
                    var l = createNode('link');
                    l.rel = 'preconnect';
                    l.href = protocol + '://' + domain;
                    appendChild(doc.head, l);
                    preconnects.push(domain);
                }
            }
        }
    };

    /**
     * Add link rel="preload"
     * @param {String} url
     */
    function preloadThumbnail(url) {
        if (url && preloads.indexOf(url) === -1) {
            var l = createNode('link');
            l.rel = 'preload';
            l.as = 'image';
            l.href = url;
            appendChild(doc.head, l);
            preloads.push(url);
        }
    }

    /**
     * Create and return HTMLElement based on specified type
     * @param {String} type
     * @returns {HTMLElement}
     */
    function createNode(type) {
        return doc.createElement(type);
    }

    /**
     * @param {HTMLElement} el
     * @param {string} className
     */
    function setClassName(el, className) {
        el.className = className;
    }

    /**
     * @param {HTMLElement} parent
     * @param {HTMLElement} child
     */
    function appendChild(parent, child) {
        parent.appendChild(child);
    }

    /**
     * Create all notices relative to the specified service
     * @param {string} serviceName
     * @param {Service} service
     * @param {boolean} hidden
     */
    var createAllNotices = function (serviceName, service, hidden) {

        // get number of iframes of current service
        var _iframes = iframeDivs[serviceName];
        var nIframes = _iframes.length;
        var languages = service.languages;

        // for each iframe
        for (var i = 0; i < nIframes; i++) {
            (function (i) {

                var video = _iframes[i];

                if (!video._hasNotice) {
                    var loadBtnText = languages[currLang].loadBtn;
                    var noticeText = languages[currLang].notice;
                    var loadAllBtnText = languages[currLang].loadAllBtn;

                    var fragment = doc.createDocumentFragment();
                    var notice = createNode('div');
                    var span = createNode('span');
                    var innerDiv = createNode('p');
                    var load_button = createNode('button');
                    var load_all_button = createNode('button');

                    var notice_text = createNode('span');
                    var ytVideoBackground = createNode('div');
                    var loaderBg = createNode('div');
                    var ytVideoBackgroundInner = createNode('div');
                    var notice_text_container = createNode('div');
                    var buttons = createNode('div');

                    load_button.type = load_all_button.type = 'button';

                    setClassName(notice_text, 'cc-text');
                    setClassName(ytVideoBackgroundInner, 'c-bg-i');

                    video._backgroundDiv = ytVideoBackgroundInner;
                    setClassName(loaderBg, 'c-ld');

                    if (typeof video._thumbnail !== 'string' || video._thumbnail !== '') {
                        setClassName(ytVideoBackground, 'c-bg');
                    }

                    var iframeTitle = video._title;
                    var fragment_2 = doc.createDocumentFragment();

                    if (iframeTitle) {
                        var title_span = createNode('span');
                        setClassName(title_span, 'c-tl');
                        title_span.insertAdjacentHTML('beforeend', iframeTitle);
                        appendChild(fragment_2, title_span);
                    }

                    load_button.textContent = loadBtnText;
                    load_all_button.textContent = loadAllBtnText;

                    appendChild(notice_text, fragment_2);
                    notice && notice_text.insertAdjacentHTML('beforeend', noticeText || "");
                    appendChild(span, notice_text);

                    setClassName(notice_text_container, 'c-t-cn');
                    setClassName(span, 'c-n-t');
                    setClassName(innerDiv, 'c-n-c');
                    setClassName(notice, 'c-nt');

                    setClassName(buttons, 'c-n-a');
                    setClassName(load_button, 'c-l-b');
                    setClassName(load_all_button, 'c-la-b');

                    if(loadBtnText.length >= 1){
                        appendChild(buttons, load_button);
                    }
                    if(loadAllBtnText.length >= 1){
                        appendChild(buttons, load_all_button);
                    }

                    appendChild(notice_text_container, span);
                    appendChild(notice_text_container, buttons);

                    appendChild(innerDiv, notice_text_container);
                    appendChild(notice, innerDiv);

                    function showVideo() {
                        hideNotice(video);
                        createIframe(video, service);
                    }

                    /* Both buttons are consent for this one service, stored like a choice in
                       the banner. The stored choice then releases every frame
                       of the service through onAccept or onChange (acceptService()). */
                    load_button.addEventListener('click', function () {
                        showVideo();
                        acceptOneService(serviceName);
                    });

                    load_all_button.addEventListener('click', function () {
                        showVideo();
                        acceptOneService(serviceName);
                        api.acceptService(serviceName);
                    });

                    appendChild(ytVideoBackground, ytVideoBackgroundInner);
                    appendChild(fragment, notice);
                    (service.thumbnailUrl || video._thumbnail) && appendChild(fragment, ytVideoBackground);
                    appendChild(fragment, loaderBg);

                    hidden && video._div.classList.add('c-h-n');

                    // Avoid reflow with fragment (only 1 appendChild)
                    appendChild(video._div, fragment);
                    video._hasNotice = true;
                }
            })(i);
        }
    };

    /**
     * Hides all notices relative to the specified service
     * and creates iframe with the video
     * @param {string} serviceName
     * @param {Service} service
     */
    var hideAllNotices = function (serviceName, service) {

        // get number of iframes of current service
        var videos = iframeDivs[serviceName];

        if ('IntersectionObserver' in window) {
            var observer = new IntersectionObserver(function (entries) {
                if (stopObserver) {
                    observer.disconnect();
                    return;
                }
                for (var i = 0; i < entries.length; ++i) {
                    if (entries[i].isIntersecting) {
                        (function (_index) {
                            setTimeout(function () {
                                var index = entries[_index].target.dataset.index;
                                createIframe(videos[index], service);
                                hideNotice(videos[index]);
                            }, _index * 50);
                            observer.unobserve(entries[_index].target);
                        })(i);
                    }
                }
            });

            videos.forEach(function (video) {
                if (!video._hasIframe)
                    observer.observe(video._div);
            });
        } else {
            for (var i = 0; i < videos.length; i++) {
                (function (index) {
                    createIframe(videos[i], service);
                    hideNotice(videos[index]);
                })(i);
            }
        }
    };


    /**
     * Show all notices relative to the specified service
     * and hides iframe with the video
     * @param {string} serviceName
     * @param {Service} service
     */
    var showAllNotices = function (serviceName, service) {

        // get number of iframes of current service
        var videos = iframeDivs[serviceName];
        var nDivs = videos.length;

        for (var i = 0; i < nDivs; i++) {
            (function (index) {
                // if doesn't have iframe => create it
                if (videos[i]._hasIframe) {
                    if (typeof service.onReject === 'function') {
                        service.onReject(videos[i]._iframe);
                        videos[i]._hasIframe = false;
                    } else {
                       removeIframe(videos[i]);

                    }
                }
                showNotice(videos[index]);
            })(i);
        }
    };

    /**
     * Validate language (make sure it exists)
     * @param {string} lang
     * @param {Object} allLanguages
     * @returns {string} language
     */
    var getValidatedLanguage = function (lang, allLanguages) {
        if (allLanguages.hasOwnProperty(lang)) {
            return lang;
        } else if (getKeys(allLanguages).length > 0) {
            if (allLanguages.hasOwnProperty(currLang)) {
                return currLang;
            } else {
                return getKeys(allLanguages)[0];
            }
        }
    };

    /**
     * Get current client's browser language
     * @returns {String} browser language
     */
    var getBrowserLang = function () {
        return navigator.language.slice(0, 2).toLowerCase()
    };

    /*
     * Content blocker, ported from the CodingFreaks banner library
     * (src/iframemanager/contentblocker.js) and its markup contract:
     *
     *   <iframe data-cf-block="iframe" data-service="youtube" hidden data-cf-src="https://..." title="..."></iframe>
     *
     * RenderUtility keeps the page's own iframe with every attribute (title, allow, width, height),
     * only src moves to data-cf-src. A placeholder goes in front of it. Once the visitor consents to
     * the service, data-cf-src moves back to src and the iframe shows. A tracking frame (a width or
     * height of at most IFRAME_SILENT_MAX_SIZE, or an inline display:none or visibility:hidden) is
     * blocked and released the same way, but without placeholder.
     *
     *   <img data-cf-block="image" data-service="gravatar" src="data:..." data-cf-src="https://...">
     *   <div data-cf-block="content" data-service="googlerecaptcha" hidden> ... </div>
     *
     * The three block types of the library. "image": data-cf-src and data-cf-srcset move back to
     * src and srcset, a placeholder only from IMAGE_PLACEHOLDER_MIN_SIZE on both sides. "content"
     * (written by the middleware around a form with a captcha, by an integrator or by the
     * ViewHelper cf:contentBlock): the wrapper loses hidden, inner elements get their data-cf-src,
     * data-cf-srcset, and on a link with a released rel their data-cf-href and
     * data-cf-imagesrcset. An inner element with a data-service of its own waits for that service.
     * Scripts inside are type="text/plain" with a data-service, consent.js revives them.
     *
     * Only markup that is held back is handled (isHeldBack()): with the site setting
     * content_blocker_enabled off the middleware leaves data-cf-block markup as written, and
     * nothing here touches it. The markup alone decides, never a flag of the generated
     * configuration: that file comes from the page cache and may still carry the state from
     * before the setting changed, while the middleware already holds the content back.
     *
     * TYPO3 addition to the library contract: data-cf-blocked-class="a b" on a content block. The
     * block is then held back by these classes instead of hidden, its content stays visible (a
     * note, a greyed out submit button), everything inside stays inert as with hidden. Release
     * removes the classes, withdrawal sets them again. Because the content stays visible, a form
     * inside could still be sent (Enter in a text field): guardSubmit() cancels every submit
     * event inside such a block until the service is released, and only there.
     *
     * Order: consent.js calls syncContentBlocks() through onBeforeScripts, after the Consent Mode
     * update and before it revives the page scripts. A widget script therefore never measures a
     * hidden wrapper.
     *
     * Withdrawal, as in the library: a released iframe or image is blocked again in place, without
     * reload. A released "content" block reloads the page, because what its scripts built keeps
     * running: syncContentBlocks() returns true and consent.js reloads after the
     * choice is saved.
     *
     * The click on "Load" is consent for this one service, stored like a choice in the banner
     * (acceptOneService()). Every text is set as text, never as markup.
     */
    var BLOCK_ATTRIBUTE = 'data-cf-block',
        BLOCK_SELECTOR = '[' + BLOCK_ATTRIBUTE + '][data-service]',
        SRC_ATTRIBUTE = 'data-cf-src',
        SRCSET_ATTRIBUTE = 'data-cf-srcset',
        HREF_ATTRIBUTE = 'data-cf-href',
        IMAGESRCSET_ATTRIBUTE = 'data-cf-imagesrcset',
        PLACEHOLDER_ATTRIBUTE = 'data-cf-placeholder',
        PH_CLASS = 'cf-ph',

        /** The block types of the contract (contentblocker.js of the library). */
        BLOCK_TYPES = ['iframe', 'image', 'content'],

        /** Largest width or height attribute at which a blocked iframe counts as a tracking frame. */
        IFRAME_SILENT_MAX_SIZE = 1,

        /**
         * Smallest width and height in CSS pixels at which a blocked image gets a placeholder,
         * below it the image stays a silent pixel. Equal to the library.
         */
        IMAGE_PLACEHOLDER_MIN_SIZE = 150,

        /** The rel values of a <link data-cf-href> a content block releases, equal to the library. */
        LINK_RELS = ['stylesheet', 'preload', 'prefetch', 'preconnect', 'dns-prefetch', 'modulepreload'],

        BLOCKED_CLASS_ATTRIBUTE = 'data-cf-blocked-class',

        /**
         * English fallbacks, identical to DEFAULT_TEXTS of the library. The frontend record of the
         * language delivers its own (content_blocker_*), an empty value falls back to these.
         * "{service}" in loadBtn becomes the service name.
         */
        DEFAULT_TEXTS = {
            loadBtn: 'Load {service}',
            details: 'Details',
            withdrawal: 'You can withdraw your consent at any time in the cookie settings.'
        },

        /**
         * @type {{_el: HTMLElement, _type: string, _service: string, _placeholder: HTMLElement|null, _released: boolean, _blockedSrc: ?string, _blockedClasses: string[], _submitGuard: ?Function, _withPlaceholder: boolean, _id: number}[]}
         */
        blocks = [],
        nextBlockId = 0,

        /** The banner API (initCookieConsent()), handed in by setConsent(). */
        consentApi = null,

        /** The delivered texts of the current language, see DEFAULT_TEXTS. */
        blockTexts = {};

    /**
     * @param {*} value
     * @returns {string}
     */
    function toText(value) {
        return typeof value === 'string' ? value.trim() : '';
    }

    /**
     * Plain text of a value that may carry markup ("<p>...</p>"). A template is inert: nothing in
     * it loads or runs.
     *
     * @param {string} html
     * @returns {string}
     */
    function plainText(html) {
        if (!html) {
            return '';
        }
        var template = doc.createElement('template');
        template.innerHTML = html;
        return template.content.textContent.replace(/\s+/g, ' ').trim();
    }

    /**
     * @param {string} tag
     * @param {string} className
     * @param {string} [content] set as text
     * @returns {HTMLElement}
     */
    function blockNode(tag, className, content) {
        var el = createNode(tag);
        el.className = className;
        if (content !== undefined) {
            el.textContent = content;
        }
        return el;
    }

    /**
     * The texts of the current language, the English default for every key missing or empty.
     *
     * @returns {{loadBtn: string, details: string, withdrawal: string}}
     */
    function resolveBlockTexts() {
        var texts = {};
        for (var key in DEFAULT_TEXTS) {
            var value = toText(blockTexts[key]);
            texts[key] = value !== '' ? value : DEFAULT_TEXTS[key];
        }
        return texts;
    }

    /**
     * The services of the visitor's valid choice, read from the stored cookie, never from the
     * toggles in the dialog. consent.js hands the cookie in through onBeforeScripts, which it
     * calls only with a valid choice (on a first choice before it marks the consent as valid).
     * Without it the banner is asked, and before setConsent() nothing is accepted.
     *
     * @param {Object} [cookie] the stored cookie content
     * @returns {string[]}
     */
    function acceptedServices(cookie) {
        if (cookie && Array.isArray(cookie.categories)) {
            return cookie.categories;
        }
        if (consentApi && typeof consentApi.validConsent === 'function' && consentApi.validConsent()) {
            return consentApi.get('categories') || [];
        }
        return [];
    }

    /**
     * Whether a blocked iframe is a tracking frame that stays without placeholder.
     *
     * @param {HTMLElement} el
     * @returns {boolean}
     */
    function iframeIsSilent(el) {
        var tiny = ['width', 'height'].some(function (name) {
            var value = el.getAttribute(name);
            return value !== null && value.trim() !== '' && parseFloat(value) <= IFRAME_SILENT_MAX_SIZE;
        });
        return tiny || el.style.display === 'none' || el.style.visibility === 'hidden';
    }

    /**
     * Width and height of a blocked image: attributes first, the rendered box otherwise.
     *
     * @param {HTMLElement} el
     * @returns {{width: number, height: number}}
     */
    function imageSize(el) {
        return {
            width: parseInt(el.getAttribute('width'), 10) || el.offsetWidth || 0,
            height: parseInt(el.getAttribute('height'), 10) || el.offsetHeight || 0
        };
    }

    /**
     * @param {HTMLElement} el
     * @returns {boolean}
     */
    function imageGetsPlaceholder(el) {
        var size = imageSize(el);
        return size.width >= IMAGE_PLACEHOLDER_MIN_SIZE && size.height >= IMAGE_PLACEHOLDER_MIN_SIZE;
    }

    /**
     * @param {HTMLElement} link
     * @returns {boolean}
     */
    function linkIsReleased(link) {
        return (link.getAttribute('rel') || '').toLowerCase().split(/\s+/).some(function (rel) {
            return LINK_RELS.indexOf(rel) !== -1;
        });
    }

    /**
     * Inner elements of a content block that wait for an address. A nested block is its own
     * block and is left alone here, scripts are revived by consent.js.
     *
     * @param {{_el: HTMLElement}} block
     * @returns {HTMLElement[]}
     */
    function innerSources(block) {
        var found = block._el.querySelectorAll('[' + SRC_ATTRIBUTE + '], [' + SRCSET_ATTRIBUTE + '], link[' + HREF_ATTRIBUTE + '], link[' + IMAGESRCSET_ATTRIBUTE + ']');
        return Array.prototype.filter.call(found, function (inner) {
            return inner.tagName !== 'SCRIPT'
                && (inner.tagName !== 'LINK' || linkIsReleased(inner))
                && inner.closest('[' + BLOCK_ATTRIBUTE + ']') === block._el;
        });
    }

    /**
     * Moves the held back addresses of an element back.
     *
     * @param {HTMLElement} el
     */
    function giveSources(el) {
        var src = el.getAttribute(SRC_ATTRIBUTE);
        var srcset = el.getAttribute(SRCSET_ATTRIBUTE);
        var isLink = el.tagName === 'LINK';
        var href = isLink ? el.getAttribute(HREF_ATTRIBUTE) : null;
        var imagesrcset = isLink ? el.getAttribute(IMAGESRCSET_ATTRIBUTE) : null;

        srcset !== null && el.getAttribute('srcset') !== srcset && el.setAttribute('srcset', srcset);
        src !== null && el.getAttribute('src') !== src && el.setAttribute('src', src);
        imagesrcset !== null && el.getAttribute('imagesrcset') !== imagesrcset && el.setAttribute('imagesrcset', imagesrcset);
        href !== null && el.getAttribute('href') !== href && el.setAttribute('href', href);
    }

    /**
     * Takes the addresses of an element again, they stay in the data-cf-* attributes.
     *
     * @param {HTMLElement} el
     */
    function takeSources(el) {
        if (el.hasAttribute(SRC_ATTRIBUTE) && el.hasAttribute('src')) {
            el.tagName === 'IFRAME' && el.setAttribute('src', 'about:blank');
            el.removeAttribute('src');
        }
        el.hasAttribute(SRCSET_ATTRIBUTE) && el.removeAttribute('srcset');
        el.tagName === 'LINK' && el.hasAttribute(HREF_ATTRIBUTE) && el.removeAttribute('href');
        el.tagName === 'LINK' && el.hasAttribute(IMAGESRCSET_ATTRIBUTE) && el.removeAttribute('imagesrcset');
    }

    /**
     * Releases the inner elements of a released content block whose service is accepted. Runs on
     * every sync, so an inner element with a service of its own follows its own consent.
     *
     * @param {{_el: HTMLElement, _service: string}} block
     * @param {string[]} accepted
     */
    function syncInner(block, accepted) {
        innerSources(block).forEach(function (inner) {
            var innerService = inner.getAttribute('data-service');
            var allowed = !innerService || innerService === block._service || accepted.indexOf(innerService) !== -1;
            allowed ? giveSources(inner) : takeSources(inner);
        });
    }

    /**
     * Applies a width or height attribute of the original to the placeholder: a number (or
     * "560px") as pixels, a percentage as it is, anything else not at all.
     *
     * @param {HTMLElement} placeholder
     * @param {string|null} value
     * @param {string} property
     */
    function applySize(placeholder, value, property) {
        var size = toText(value);
        if (/^\d+(\.\d+)?(px)?$/.test(size) && parseFloat(size) > 0) {
            placeholder.style[property] = parseFloat(size) + 'px';
        } else if (property === 'width' && /^\d+(\.\d+)?%$/.test(size)) {
            placeholder.style.width = size;
        }
    }

    /**
     * Loads the thumbnail behind the placeholder once it is visible, through the same
     * thumbnailUrl as the old markup (the extension's own thumbnail endpoint when the thumbnail
     * API is on). Nothing without a thumbnailUrl.
     *
     * @param {{_el: HTMLElement, _service: string, _placeholder: HTMLElement}} block
     * @param {HTMLElement} background
     */
    function loadBlockThumbnail(block, background) {
        var service = services && services[block._service];
        var thumbnailUrl = service && service.thumbnailUrl;
        var src = block._el.getAttribute(SRC_ATTRIBUTE) || '';

        if (!thumbnailUrl || src === '' || !('IntersectionObserver' in window)) {
            return;
        }

        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) {
                    return;
                }
                observer.disconnect();

                var url = thumbnailUrl;
                if (typeof url === 'string' && url.indexOf('##CF-BUILDTHUMBNAIL##') !== -1) {
                    var params = 'cf_width=' + entry.boundingClientRect.width + '&cf_height=' + entry.boundingClientRect.height;
                    try {
                        url = url.replace('##CF-BUILDTHUMBNAIL##', btoa(src.indexOf('?') !== -1 ? src + '&' + params : src + '?' + params));
                    } catch (e) {
                        return;
                    }
                }

                loadThumbnail(url, {
                    _id: src,
                    _thumbnail: undefined,
                    _thumbnailPreload: false,
                    _backgroundDiv: background
                });
            });
        });

        observer.observe(block._placeholder);
    }

    /**
     * Builds the placeholder of one block: service name, notice, withdrawal hint, "Load" and
     * "Details". A value the config does not carry leaves its line out.
     *
     * @param {{_el: HTMLElement, _type: string, _service: string, _id: number}} block
     * @returns {HTMLElement}
     */
    function buildPlaceholder(block) {
        var service = (services && services[block._service]) || {};
        var own = (service.languages && service.languages[currLang]) || {};
        var texts = resolveBlockTexts();
        var idBase = PH_CLASS + '-' + block._id;
        var describedBy = [];

        var label = toText(service.label) || block._service;

        var placeholder = blockNode('div', PH_CLASS);
        placeholder.setAttribute(PLACEHOLDER_ATTRIBUTE, block._service);
        placeholder.setAttribute('data-cf-type', block._type);
        placeholder.setAttribute('role', 'group');
        placeholder.setAttribute('aria-labelledby', idBase + '-title');

        if (service.thumbnailUrl && block._type === 'iframe') {
            var background = blockNode('div', PH_CLASS + '__bg');
            background.setAttribute('aria-hidden', 'true');
            placeholder.appendChild(background);
        }

        var title = blockNode('p', PH_CLASS + '__title', label);
        title.id = idBase + '-title';
        placeholder.appendChild(title);

        var notice = plainText(toText(own.notice));
        if (notice) {
            var noticeEl = blockNode('p', PH_CLASS + '__notice', notice);
            noticeEl.id = idBase + '-notice';
            describedBy.push(noticeEl.id);
            placeholder.appendChild(noticeEl);
        }

        var withdrawal = blockNode('p', PH_CLASS + '__withdrawal', texts.withdrawal);
        withdrawal.id = idBase + '-withdrawal';
        describedBy.push(withdrawal.id);
        placeholder.appendChild(withdrawal);

        var actions = blockNode('div', PH_CLASS + '__actions');

        var loadBtn = blockNode('button', PH_CLASS + '__load', toText(own.loadBtn) || texts.loadBtn.split('{service}').join(label));
        loadBtn.type = 'button';
        loadBtn.setAttribute('aria-describedby', describedBy.join(' '));
        loadBtn.addEventListener('click', function () {
            loadFromPlaceholder(block);
        });
        actions.appendChild(loadBtn);

        var detailsBtn = blockNode('button', PH_CLASS + '__details', texts.details);
        detailsBtn.type = 'button';
        detailsBtn.setAttribute('aria-describedby', title.id);
        detailsBtn.addEventListener('click', function () {
            openDetails(block._service);
        });
        actions.appendChild(detailsBtn);

        placeholder.appendChild(actions);

        /* The size of the original where it states one, so the page jumps little on release. The
           height is a minimum: the text may need more room than a small original offers. */
        applySize(placeholder, block._el.getAttribute('width'), 'width');
        applySize(placeholder, block._el.getAttribute('height'), 'minHeight');

        return placeholder;
    }

    function showPlaceholder(block) {
        if (!block._withPlaceholder || (block._placeholder && block._placeholder.isConnected)) {
            return;
        }
        block._placeholder = buildPlaceholder(block);
        block._el.parentNode.insertBefore(block._placeholder, block._el);

        /* An image is visible as a pixel. With a placeholder in front it would be a stray dot. */
        block._type === 'image' && block._el.setAttribute('hidden', '');

        var background = block._placeholder.querySelector('.' + PH_CLASS + '__bg');
        background && loadBlockThumbnail(block, background);
    }

    function removePlaceholder(block) {
        block._placeholder && block._placeholder.parentNode && block._placeholder.parentNode.removeChild(block._placeholder);
        block._placeholder = null;
    }

    /**
     * @param {{_el: HTMLElement, _type: string, _service: string}} block
     * @param {string[]} accepted
     */
    function release(block, accepted) {
        var el = block._el;

        removePlaceholder(block);
        block._type !== 'content' && giveSources(el);
        el.removeAttribute('hidden');
        block._blockedClasses.forEach(function (name) {
            el.classList.remove(name);
        });
        guardSubmit(block, false);
        block._released = true;

        block._type === 'content' && syncInner(block, accepted);
    }

    /**
     * Blocks again after a withdrawal, in place. The frame is navigated to about:blank first, so
     * the vendor page stops: Chrome also does that when src is only removed (measured 30.11.2026),
     * but the HTML standard lists no navigation for a removed src. Then src goes, so the element
     * is as RenderUtility wrote it (address in data-cf-src).
     *
     * @param {{_el: HTMLElement, _type: string}} block
     * @returns {boolean} true if the page has to reload (a released content block)
     */
    function reblock(block) {
        var el = block._el;

        if (block._type === 'image') {
            el.removeAttribute('srcset');
            block._blockedSrc !== null ? el.setAttribute('src', block._blockedSrc) : el.removeAttribute('src');
        } else {
            block._blockedClasses.length > 0
                ? block._blockedClasses.forEach(function (name) {
                    el.classList.add(name);
                })
                : el.setAttribute('hidden', '');
            guardSubmit(block, true);
            block._type === 'iframe' ? takeSources(el) : innerSources(block).forEach(takeSources);
        }

        block._released = false;
        showPlaceholder(block);

        return block._type === 'content';
    }

    /**
     * Brings every block in line with the stored choice. Idempotent.
     *
     * @param {Object} [cookie] the stored cookie content, see acceptedServices()
     * @returns {boolean} true if a released content block was withdrawn, the page then has to reload
     */
    function syncContentBlocks(cookie) {
        var reload = false;
        var accepted = acceptedServices(cookie);

        for (var i = 0; i < blocks.length; i++) {
            var block = blocks[i];

            if (!block._el.isConnected) {
                removePlaceholder(block);
                continue;
            }

            if (accepted.indexOf(block._service) !== -1) {
                block._released ? (block._type === 'content' && syncInner(block, accepted)) : release(block, accepted);
            } else if (block._released) {
                reblock(block) && (reload = true);
            } else {
                showPlaceholder(block);
            }
        }

        return reload;
    }

    /**
     * Consent to one service, stored like a choice in the banner: the services
     * of the stored cookie plus this one, also after an earlier rejection, never the toggles of
     * the dialog. Required services stay, accept() adds them back. Without an earlier choice the
     * banner closes afterwards. The choice is logged locally as event "load" (onConsent).
     *
     * @param {string} service
     * @returns {boolean} false if the banner is not there or does not know the service
     */
    function acceptOneService(service) {
        var cc = consentApi;

        /* Without #cc_div the banner never ran (hide_from_bots): there is no choice to store. */
        if (!cc || !service || typeof cc.validConsent !== 'function' || !doc.getElementById('cc_div')) {
            return false;
        }

        var hadChoice = cc.validConsent();
        var stored = hadChoice ? (cc.get('categories') || []) : [];
        var toAccept = stored.slice();
        toAccept.indexOf(service) === -1 && toAccept.push(service);

        cc.accept(toAccept, [], 'load');
        !hadChoice && cc.hide();

        return cc.validConsent() && cc.allowedCategory(service);
    }

    function loadFromPlaceholder(block) {
        if (!acceptOneService(block._service)) {
            return;
        }

        /* Focus moves to the content, it would otherwise fall on <body> with the button gone. */
        var target = block._el;
        if (block._released && target.isConnected) {
            target.hasAttribute('tabindex') || target.setAttribute('tabindex', '-1');
            target.focus();
        }
    }

    /**
     * Opens the cookie settings at this service: its category and its service row expanded, the
     * row scrolled into view and focused after the dialog has set its own focus (200 ms in
     * showSettings()).
     *
     * @param {string} service
     */
    function openDetails(service) {
        var cc = consentApi;
        if (!cc || typeof cc.showSettings !== 'function') {
            return;
        }

        cc.showSettings(0);

        var settings = doc.getElementById('s-cnt');
        var escaped = window.CSS && typeof CSS.escape === 'function' ? CSS.escape(service) : service;
        var toggle = settings && settings.querySelector('input.c-tgl[value="' + escaped + '"]');
        if (!toggle) {
            return;
        }

        var category = toggle.closest('.cfwrapper');
        var categoryBtn = category && category.querySelector('.b-tl');
        var categorySection = category && category.querySelector('.block-section');
        if (categoryBtn && categorySection && !categorySection.classList.contains('opencategory')) {
            categoryBtn.click();
        }

        var row = toggle.closest('.c-bl');
        var rowBtn = row && row.querySelector('.b-tl');
        if (rowBtn && rowBtn.tagName === 'BUTTON' && !row.classList.contains('act')) {
            rowBtn.click();
        }

        setTimeout(function () {
            var focusTarget = rowBtn || toggle;
            focusTarget.scrollIntoView && focusTarget.scrollIntoView({block: 'center'});
            focusTarget.focus();
        }, 250);
    }

    /**
     * Cancels the submit of a form inside a content block that is held back by
     * data-cf-blocked-class, while it is held back. Such a block stays visible, so Enter in a
     * text field would send the form without the captcha of the service. The listener sits on
     * the block in the capture phase, so it runs before the form's own submit handlers, and
     * stops them too. A block held back by hidden needs none: nothing in it can be used.
     * form.submit() fires no submit event and is not caught, the inert captcha script cannot
     * call it anyway.
     *
     * @param {{_el: HTMLElement, _type: string, _blockedClasses: string[], _submitGuard: ?Function}} block
     * @param {boolean} on
     */
    function guardSubmit(block, on) {
        if (block._type !== 'content' || block._blockedClasses.length === 0) {
            return;
        }
        if (on && !block._submitGuard) {
            block._submitGuard = function (event) {
                event.preventDefault();
                event.stopPropagation();
                event.stopImmediatePropagation();
            };
            block._el.addEventListener('submit', block._submitGuard, true);
        } else if (!on && block._submitGuard) {
            block._el.removeEventListener('submit', block._submitGuard, true);
            block._submitGuard = null;
        }
    }

    /**
     * The classes of data-cf-blocked-class, empty if the block is held back by hidden.
     *
     * @param {HTMLElement} el
     * @returns {string[]}
     */
    function blockedClasses(el) {
        return (el.getAttribute(BLOCKED_CLASS_ATTRIBUTE) || '').split(/\s+/).filter(function (name) {
            return /^-?[A-Za-z_][A-Za-z0-9_-]*$/.test(name);
        });
    }

    /**
     * Whether the element is in the held back state of the contract, as the middleware or an
     * integrator wrote it: hidden or all its blocked classes for a block, an address only in
     * data-cf-src for an iframe or an image.
     *
     * @param {HTMLElement} el
     * @param {string} type
     * @returns {boolean}
     */
    function isHeldBack(el, type) {
        if (type === 'content') {
            var classes = blockedClasses(el);
            return el.hasAttribute('hidden') || (classes.length > 0 && classes.every(function (name) {
                return el.classList.contains(name);
            }));
        }
        var src = el.getAttribute('src');
        return el.hasAttribute('hidden')
            || (el.hasAttribute(SRC_ATTRIBUTE) && (src === null || src === '' || src.indexOf('data:') === 0));
    }

    /**
     * Registers one element as a block, once.
     *
     * @param {HTMLElement} el
     */
    function registerBlock(el) {
        for (var i = 0; i < blocks.length; i++) {
            if (blocks[i]._el === el) {
                return;
            }
        }

        var type = el.getAttribute(BLOCK_ATTRIBUTE);
        var service = el.getAttribute('data-service');

        if (BLOCK_TYPES.indexOf(type) === -1 || !service || !isHeldBack(el, type)) {
            return;
        }

        /* A service the banner does not know cannot be consented to: the element stays inert and
           gets no placeholder, because its "Load" could store nothing. */
        if (!services || !Object.prototype.hasOwnProperty.call(services, service)) {
            console.warn('CookieConsent: data-cf-block with data-service="' + service + '", a service this banner does not know. It stays blocked.');
            return;
        }

        var block = {
            _el: el,
            _type: type,
            _service: service,
            _placeholder: null,
            _released: false,
            _blockedSrc: type === 'image' ? el.getAttribute('src') : null,
            _blockedClasses: type === 'content' ? blockedClasses(el) : [],
            _submitGuard: null,
            _withPlaceholder: type === 'image'
                ? imageGetsPlaceholder(el)
                : type !== 'iframe' || !iframeIsSilent(el),
            _id: nextBlockId++
        };
        guardSubmit(block, true);
        blocks.push(block);
    }

    var api = {

        /**
         * Hands in the banner API, called by the generated configuration right after
         * initCookieConsent() and before cc.run().
         *
         * @param {Object} cc
         */
        setConsent: function (cc) {
            consentApi = cc;
        },

        /**
         * Brings the content blocks in line with the stored choice, see syncContentBlocks().
         *
         * @param {Object} [cookie] the stored cookie content, as onBeforeScripts receives it
         * @returns {boolean} true if the page has to reload (a released content block was withdrawn)
         */
        syncContentBlocks: function (cookie) {
            return syncContentBlocks(cookie);
        },

        /**
         * Consent to one service, see acceptOneService().
         *
         * @param {string} serviceName
         * @returns {boolean}
         */
        acceptOneService: function (serviceName) {
            return acceptOneService(serviceName);
        },

        /**
         * 1. Set cookie (if not alredy set)
         * 2. show iframes (relative to the specified service)
         * @param {string} serviceName
         */
        acceptService: function (serviceName) {
            stopObserver = false;

            if (serviceName === 'all') {
                var length = serviceNames.length;
                for (var i = 0; i < length; i++) {
                    var serviceName = serviceNames[i];
                    acceptHelper(serviceName, services[serviceName]);
                }
            } else if (serviceNames.indexOf(serviceName) > -1) {
                acceptHelper(serviceName, services[serviceName]);
            }

            function acceptHelper(serviceName, service) {

                hideAllNotices(serviceName, service);
            }
        },

        /**
         * 1. set cookie
         * 2. hide all notices
         * 3. how iframes (relative to the specified service)
         * @param {string} service_name
         */
        rejectService: function (serviceName) {
            if (serviceName === 'all') {
                stopObserver = true;
                var length = serviceNames.length;
                for (var i = 0; i < length; i++) {
                    var serviceName = serviceNames[i];
                    rejectHelper(serviceName, services[serviceName]);
                }
            } else {
                if (serviceNames.indexOf(serviceName) > -1) {
                    rejectHelper(serviceName, services[serviceName]);
                }
            }

            function rejectHelper(serviceName, service) {
                if(getCookie("cf_cookie").length > 1){
                    var obj = JSON.parse(getCookie("cf_cookie"));
                    if(obj.categories.indexOf((service.cookie.name) != -1))
                    {
                        eraseCookie(service.cookie);
                    }
                }

                showAllNotices(serviceName, service);
            }
        },

        observe: function (target, callback) {
            var observer = new MutationObserver(function (mutations) {
                mutations.forEach(function (mutation) {
                    if (mutation.type === 'childList') {
                        setTimeout(function () {
                            callback(target.querySelector('iframe'));
                        }, 300);

                        // later, you can stop observing
                        observer.disconnect();
                        return;
                    }
                });
            });

            if (target.querySelector('iframe')) {
                setTimeout(function () {
                    callback(target.querySelector('iframe'));
                }, 300);
            } else {
                // pass in the target node, as well as the observer options
                observer.observe(target, {
                    attributes: false,
                    childList: true,
                    subtree: false
                });
            }
        },

        run: function (_config) {
            /**
             * Object with all services config.
             */
            services = _config.services;

            /**
             * Array containing the names of all services
             */
            serviceNames = getKeys(services);

            /**
             * Number of services
             */
            var nServices = serviceNames.length;

            // if there are no services => don't do anything
            if (nServices === 0) {
                return;
            }

            blockTexts = (_config.texts && typeof _config.texts === 'object') ? _config.texts : {};

            // Set curr lang
            currLang = _config.currLang;
            var languages = services[serviceNames[0]].languages;

            if (_config.autoLang === true) {
                currLang = getValidatedLanguage(getBrowserLang(), languages);
            } else {
                if (typeof _config.currLang === 'string') {
                    currLang = getValidatedLanguage(_config.currLang, languages);
                }
            }

            // for each service
            for (var i = 0; i < nServices; i++) {

                /**
                 * Name of current service
                 */
                var serviceName = serviceNames[i];

                // add new empty array of videos (with current service name as property)
                iframeDivs[serviceName] = [];

                /**
                 * iframes/divs in the dom that have data-service value as current service name
                 */
                /**
                 * @type {NodeListOf<HTMLDivElement>}
                 */
                var foundDivs = doc.querySelectorAll('div[data-service="' + serviceName + '"]:not([' + BLOCK_ATTRIBUTE + '])');


                /**
                 * number of iframes with current service
                 */
                var nDivs = foundDivs.length;

                // if no iframes found => go to next service
                if (nDivs === 0) {
                    continue;
                }

                // add each iframe to array of iframes of the current service
                for (var j = 0; j < nDivs; j++) {
                    foundDivs[j].dataset.index = j;
                    iframeDivs[serviceName].push(getVideoProp(foundDivs[j]));
                }

                var currService = services[serviceName];

                // check if cookie for current service is set
                var cookie_name = currService.cookie.name;

                // get current service's cookie value
                if(getCookie("cf_cookie").length <= 0){
                     createAllNotices(serviceName, currService, false);
                }else{
                    var obj = JSON.parse(getCookie("cf_cookie"));
                    if(obj.categories.indexOf(cookie_name) != -1)
                    {
                        createAllNotices(serviceName, currService, true);
                        hideAllNotices(serviceName, currService);
                    } else {
                        createAllNotices(serviceName, currService, false);
                    }
                }



                lazyLoadThumnails(serviceName, currService.thumbnailUrl);
            }

            /* The content blocks: registered and with placeholder now, released by the first
               syncContentBlocks() of consent.js if the stored choice allows it. That runs in the
               same task, so a returning visitor never sees the placeholder. Only blocks that are
               held back (isHeldBack()), markup the middleware left as written stays untouched. */
            var foundBlocks = doc.querySelectorAll(BLOCK_SELECTOR);
            for (var k = 0; k < foundBlocks.length; k++) {
                registerBlock(foundBlocks[k]);
            }
            syncContentBlocks();
        }
    };

    var fn_name = 'iframemanager';

    window[fn_name] = function () {
        window[fn_name] = undefined;
        return api;
    };

})();