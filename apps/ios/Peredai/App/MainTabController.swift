import SwiftUI
import UIKit
import WebKit

/// Вкладки над одним живим сайтом: Квартири · Історія · Статистика · Налаштування, як нижні вкладки сайту (їх сайт у застосунку ховає).
/// 209-а (власник 23.12): на iPhone — своя плаваюча капсула GlassTabBar, що меншає при гортанні (сторінка йде під нею, без смуги позаду);
/// на iPad — системний UITabBarController, як і був. На перших екранах вкладок рідної панелі із заголовком немає — лише всередині, з «‹».
/// Перемикання вкладки = маршрут сайту; сайт сам каже, яка вкладка його
/// (свайп «назад», посилання всередині), а на екранах вводу (майстри, внесення показань) вкладки ховаються — як на сайті.
/// 156-а (крок 3 плану навігації): ввід і передача показань — листом знизу (той самий WKWebView переїжджає в лист),
/// квартира — назвою під заголовком і меню на ньому.
final class MainTabController: UIViewController, UITabBarControllerDelegate, UIAdaptivePresentationControllerDelegate {
    private struct Tab { let route: String; let title: String; let symbol: String }
    private let defs: [Tab] = [
        Tab(route: "home", title: L10n.tabHome, symbol: "house"),
        Tab(route: "history", title: L10n.tabHistory, symbol: "list.bullet.rectangle"),
        Tab(route: "stats", title: L10n.tabStats, symbol: "chart.bar"),
        Tab(route: "prefs", title: L10n.tabPrefs, symbol: "slider.horizontal.3"),
    ]
    private var host: WebHost { WebHost.shared }
    private var started = false
    /// Навігації вкладок: на iPhone — одна (вкладка — лише маршрут сайту), на iPad — по одній на вкладку в системному UITabBarController.
    private var navs: [UINavigationController] = []
    private var pad: UITabBarController?
    private var glass: GlassTabBar?
    private var current = 0
    private var barHidden = false
    /// Гортання сторінки: останнє положення й накопичений шлях в один бік.
    private var scrollObs: NSKeyValueObservation?
    private var lastY: CGFloat = 0
    private var scrollAcc: CGFloat = 0
    private var siteBg = ""
    /// Лист вводу показань (поки відкритий, сайт — у ньому) і знімок сторінки під ним у вкладці.
    private var sheet: SheetController?
    private var placeholder: UIView?

    override func viewDidLoad() {
        super.viewDidLoad()
        view.backgroundColor = UIColor(named: "Housing")
        if UIDevice.current.userInterfaceIdiom == .phone { setupPhone() } else { setupPad() }
        host.onRoute = { [weak self] r in self?.siteRoute(r) }
        host.onPopup = { [weak self] vc in self?.presentTop(vc) }
        host.onDirty = { [weak self] on in self?.sheet?.isModalInPresentation = on }
        host.onSched = { [weak self] p in self?.updateAccessory(p) }
        attachWeb(to: rootVC(0)?.view)
    }

    /// Один екран із панеллю навігації під сайт; панель на корені вкладки схована (siteRoute).
    private func makeNav(_ t: Tab) -> UINavigationController {
        let vc = UIViewController()
        vc.view.backgroundColor = UIColor(named: "Housing")
        vc.navigationItem.title = t.title
        vc.navigationItem.largeTitleDisplayMode = .never
        let nav = UINavigationController(rootViewController: vc)
        nav.navigationBar.prefersLargeTitles = false
        nav.setNavigationBarHidden(true, animated: false)
        return nav
    }

    private func embed(_ child: UIViewController) {
        addChild(child)
        child.view.frame = view.bounds
        child.view.autoresizingMask = [.flexibleWidth, .flexibleHeight]
        view.addSubview(child.view)
        child.didMove(toParent: self)
    }

    private func setupPhone() {
        let nav = makeNav(defs[0])
        navs = [nav]
        embed(nav)
        let bar = GlassTabBar(items: defs.map { GlassTabBar.Item(title: $0.title, symbol: $0.symbol) })
        bar.onSelect = { [weak self] i in self?.choose(i) }
        glass = bar
        view.addSubview(bar)
        accessoryBox.translatesAutoresizingMaskIntoConstraints = false
        accessoryBox.isHidden = true
        view.addSubview(accessoryBox)
        GlassTabBar.roundCapsule(accessoryBox)
        if #unavailable(iOS 26.0) { accessoryBox.layer.cornerRadius = Self.accessoryHeight / 2 }
        // трохи нижче безпечної зони, як системні вкладки iOS 26; на iPhone з кнопкою — 10 від краю
        let bottom = bar.bottomAnchor.constraint(equalTo: view.bottomAnchor, constant: -Self.barGap(0))
        barBottom = bottom
        NSLayoutConstraint.activate([
            bottom,
            bar.centerXAnchor.constraint(equalTo: view.centerXAnchor),
            accessoryBox.centerXAnchor.constraint(equalTo: view.centerXAnchor),
            accessoryBox.widthAnchor.constraint(equalTo: view.widthAnchor, constant: -32),
            accessoryBox.heightAnchor.constraint(equalToConstant: Self.accessoryHeight),
            accessoryBox.bottomAnchor.constraint(equalTo: bar.topAnchor, constant: -8),
        ])
        scrollObs = host.webView.scrollView.observe(\.contentOffset, options: [.new]) { [weak self] _, _ in
            MainActor.assumeIsolated { self?.scrolled() }
        }
    }

    private func setupPad() {
        navs = defs.enumerated().map { i, t in
            let nav = makeNav(t)
            nav.tabBarItem = UITabBarItem(title: t.title, image: UIImage(systemName: t.symbol), tag: i)
            return nav
        }
        let tabs = UITabBarController()
        tabs.delegate = self
        tabs.viewControllers = navs
        pad = tabs
        embed(tabs)
    }

    // MARK: — 209-а: плаваючі вкладки iPhone

    private var barBottom: NSLayoutConstraint?
    private let accessoryBox = UIVisualEffectView(effect: GlassTabBar.material())
    private static let accessoryHeight: CGFloat = 48

    /// Відступ капсули від низу екрана: лінія «додому» (34) → 22, без неї → 10.
    private static func barGap(_ safeBottom: CGFloat) -> CGFloat { max(10, safeBottom - 12) }

    override func viewDidLayoutSubviews() {
        super.viewDidLayoutSubviews()
        glass?.fit(width: view.bounds.width)
        updateInsets()
    }

    override func viewSafeAreaInsetsDidChange() {
        super.viewSafeAreaInsetsDidChange()
        updateInsets()
    }

    /// Сторінка йде під капсулою до самого низу; скільки під нею закрито — безпечною зоною: сайт бере її з env(safe-area-inset-bottom)
    /// і лишає останньому рядку місце. Висота — повної капсули (мала її не міняє, щоб сторінка не перераховувалась при гортанні).
    private func updateInsets() {
        guard let nav = navs.first, glass != nil else { return }
        let gap = Self.barGap(view.safeAreaInsets.bottom)
        if let c = barBottom, abs(c.constant + gap) > 0.5 { c.constant = -gap }
        let above = gap + GlassTabBar.fullHeight + (accessoryBox.isHidden ? 0 : Self.accessoryHeight + 8)
        let extra = barHidden ? 0 : max(0, above - view.safeAreaInsets.bottom)
        if abs(nav.additionalSafeAreaInsets.bottom - extra) > 0.5 { nav.additionalSafeAreaInsets.bottom = extra }
    }

    /// Гортають униз — капсула меншає (плашка строку над нею ховається), гортають угору чи верх сторінки — повна. Ті самі пороги, що на сайті (navMin).
    /// «Гумка» за краями — не напрямок. VoiceOver — завжди повна.
    private func scrolled() {
        let sv = host.webView.scrollView
        let maxY = max(0, sv.contentSize.height - sv.bounds.height)
        let y = min(max(0, sv.contentOffset.y), maxY)
        let d = y - lastY
        lastY = y
        guard glass != nil, sheet == nil else { return }
        if y < 24 || maxY < 120 || UIAccessibility.isVoiceOverRunning { scrollAcc = 0; setCompact(false); return }
        guard d != 0 else { return }
        scrollAcc = (d > 0) == (scrollAcc > 0) ? scrollAcc + d : d
        if scrollAcc > 24 { setCompact(true) } else if scrollAcc < -16 { setCompact(false) }
    }

    private func setCompact(_ on: Bool) {
        guard let bar = glass, bar.isCompact != on else { return }
        bar.setCompact(on)
        guard !accessoryBox.isHidden else { return }
        UIView.animate(withDuration: 0.2, delay: 0, options: [.beginFromCurrentState, .allowUserInteraction]) { self.showAccessory(!on) }
    }

    /// Плашка строку: сховати / показати матеріалом (прозорість самого UIVisualEffectView ламає скло й розмиття).
    private func showAccessory(_ on: Bool) {
        accessoryBox.effect = on ? GlassTabBar.material() : nil
        accessoryBox.contentView.alpha = on ? 1 : 0
        accessoryBox.isUserInteractionEnabled = on
    }

    /// Вкладку вибрала людина: iPhone — капсулою, iPad — системною панеллю.
    private func choose(_ i: Int) {
        guard i < defs.count else { return }
        mark(i)
        setCompact(false)
        attachWeb(to: rootVC(i)?.view)
        UISelectionFeedbackGenerator().selectionChanged()
        host.go(defs[i].route)
    }

    /// Підсвітити вкладку (без переходу).
    private func mark(_ i: Int) {
        current = i
        glass?.select(i)
        if let pad, pad.selectedIndex != i { pad.selectedIndex = i }
    }

    /// Тема сайту може не збігатися з темою iPhone (за замовчуванням сайт темний): капсула, панель і смуга під годинником — у темі й кольорі сайту.
    private func applySiteTheme(_ r: SiteRoute) {
        let style: UIUserInterfaceStyle = r.theme == "dark" ? .dark : r.theme == "light" ? .light : .unspecified
        if let w = view.window, w.overrideUserInterfaceStyle != style { w.overrideUserInterfaceStyle = style }
        guard r.bg != siteBg, let c = UIColor(siteHex: r.bg) else { return }
        siteBg = r.bg
        view.backgroundColor = c
        for i in navs.indices { rootVC(i)?.view.backgroundColor = c }
        host.webView.backgroundColor = c
        host.webView.scrollView.backgroundColor = c
    }

    override func viewDidAppear(_ animated: Bool) {
        super.viewDidAppear(animated)
        if !started {
            started = true
            host.start()
            #if DEBUG
            // CI (скрини): -PeredaiScroll 500 — прогорнути сторінку, щоб побачити малу капсулу вкладок
            let sy = UserDefaults.standard.integer(forKey: "PeredaiScroll")
            if sy > 0 {
                DispatchQueue.main.asyncAfter(deadline: .now() + 11) { [weak self] in
                    self?.host.webView.scrollView.setContentOffset(CGPoint(x: 0, y: sy), animated: true)
                }
            }
            #endif
        }
    }

    func tabBarController(_ tbc: UITabBarController, didSelect vc: UIViewController) {
        guard let i = navs.firstIndex(where: { $0 === vc }) else { return }
        choose(i)
    }

    /// Сайт перейшов сам (посилання, «назад», нагадування) — підсвітити його вкладку, на екранах вводу сховати вкладки,
    /// на панелі — назва екрана і «‹» / «Скасувати» (куди — вирішує сайт: TeploHost.back).
    private func siteRoute(_ r: SiteRoute) {
        applySiteTheme(r)
        if r.sheet {
            openSheet()
            if let s = sheet { configureSheet(s, r) }
            return
        }
        closeSheet()
        if let i = defs.firstIndex(where: { $0.route == r.tab }), i != current { mark(i) }
        attachWeb(to: rootVC(current)?.view)
        dropPlaceholder()
        setBarHidden(r.bare)
        // 209-а: перший екран вкладки — без панелі із заголовком (назву видно на вкладці, вибір квартири й виду — на сторінці); усередині — панель з «‹»
        if let nav = rootVC(current)?.navigationController, nav.isNavigationBarHidden != r.up.isEmpty {
            nav.setNavigationBarHidden(r.up.isEmpty, animated: false)
        }
        guard let item = rootVC(current)?.navigationItem else { return }
        item.title = r.title.isEmpty ? defs[current].title : r.title
        item.titleView = titleView(r, title: item.title ?? "")
        if r.up.isEmpty {
            item.leftBarButtonItem = nil
        } else if r.bare {
            let b = UIBarButtonItem(title: r.cancel.isEmpty ? L10n.cancel : r.cancel, primaryAction: UIAction { [weak self] _ in self?.host.back() })
            item.leftBarButtonItem = b
        } else {
            let b = UIBarButtonItem(image: UIImage(systemName: "chevron.backward"), primaryAction: UIAction { [weak self] _ in self?.host.back() })
            b.accessibilityLabel = r.back.isEmpty ? L10n.back : r.back
            item.leftBarButtonItem = b
        }
        // праворуч: 157-а — «+» сторінки лічильника, меню видів (> 4 видів). «Відгук» на корені «Налаштувань» — рядком сторінки «Написати нам» (209-а)
        var right: [UIBarButtonItem] = []
        if !r.add.isEmpty { right.append(addItem(r.add)) }
        if !r.kinds.isEmpty { right.append(kindsItem(r)) }
        item.rightBarButtonItems = right
    }

    // MARK: — 157-а: «+» і меню видів на панелі

    /// Головна дія сторінки лічильника («Внести показання», «Сплатити вивіз») — «+» праворуч на панелі (HIG: одна кнопка в заголовку).
    private func addItem(_ label: String) -> UIBarButtonItem {
        let b = UIBarButtonItem(systemItem: .add, primaryAction: UIAction { [weak self] _ in
            UIImpactFeedbackGenerator(style: .light).impactOccurred()
            self?.host.add()
        })
        b.accessibilityLabel = label
        return b
    }

    /// Види історії / статистики, коли їх більше 4: pull-down «Світло ⌄» (поточний — з галочкою), як фільтр у «Пошті».
    private func kindsItem(_ r: SiteRoute) -> UIBarButtonItem {
        let acts = r.kinds.map { k in
            UIAction(title: k.name, image: UIImage(systemName: MeterKind.symbol(k.k)), state: k.on ? .on : .off) { [weak self] _ in
                if !k.on { UISelectionFeedbackGenerator().selectionChanged(); self?.host.view(k.k) }
            }
        }
        let cur = r.kinds.first(where: { $0.on })?.name ?? r.kindsLbl
        var c = UIButton.Configuration.plain()
        var ta = AttributeContainer()
        ta.uiKit.font = UIFont.preferredFont(forTextStyle: .body)
        c.attributedTitle = AttributedString(cur, attributes: ta)
        c.image = UIImage(systemName: "chevron.down", withConfiguration: UIImage.SymbolConfiguration(pointSize: 12, weight: .semibold))
        c.imagePlacement = .trailing
        c.imagePadding = 4
        c.contentInsets = NSDirectionalEdgeInsets(top: 4, leading: 8, bottom: 4, trailing: 8)
        let btn = UIButton(configuration: c)
        btn.menu = UIMenu(title: r.kindsLbl, children: acts)
        btn.showsMenuAsPrimaryAction = true
        btn.accessibilityLabel = r.kindsLbl + ": " + cur
        return UIBarButtonItem(customView: btn)
    }

    // MARK: — 157-а: плашка над вкладками (як міні-плеєр «Музики») — в останні дні вікна

    private var accessoryKey = ""

    /// Найближчий непереданий строк у межах `soon` (4) днів — «Світло — до 3 грудня · Внести»; дотик — на лічильник. Немає — плашки немає.
    /// Та сама умова, що в Live Activity й нагадуваннях (строки — з сайту, застосунок їх не вигадує).
    private func updateAccessory(_ p: SchedPayload) {
        let cal = Calendar.current
        let today = Day.parse(p.today) ?? cal.startOfDay(for: Date())
        var soon = p.soon
        #if DEBUG
        let ds = UserDefaults.standard.integer(forKey: "PeredaiSoon")
        if ds > 0 { soon = ds }
        #endif
        let open = p.items.compactMap { it -> (SchedItem, Date)? in
            guard !it.done, let due = Day.parse(it.due) else { return nil }
            let left = cal.dateComponents([.day], from: today, to: due).day ?? 99
            return left >= 0 && left <= soon ? (it, due) : nil
        }.sorted { $0.1 < $1.1 }
        guard let first = open.first else {
            if !accessoryKey.isEmpty { accessoryKey = ""; setAccessory(nil) }
            return
        }
        let it = first.0, due = first.1
        // «Гаряча вода — до 20 листопада»; квартир кілька — назва квартири другим рядком (скрин CI: в один рядок строк обрізався)
        let places = Set(p.items.map(\.p)).count
        let text = Reminders.fill(p.txt.body.replacingOccurrences(of: " · {p}", with: ""), it, due)
        let sub = places > 1 ? it.pn : ""
        let go = it.pay ? (p.txt.acc_pay ?? L10n.t("Сплатити", "Оплатить")) : (p.txt.acc_go ?? L10n.t("Внести", "Внести"))
        let key = [it.k, it.p, it.due, text, sub, go].joined(separator: "|")
        guard key != accessoryKey else { return }
        accessoryKey = key
        let v = WindowAccessoryView(kind: it.k, text: text, sub: sub, go: go)
        let route = it.go, place = it.p
        v.onTap = { [weak self] in
            UIImpactFeedbackGenerator(style: .light).impactOccurred()
            self?.host.open(g: route, place: place)
        }
        setAccessory(v)
    }

    /// iPhone — своя капсула над вкладками; iPad — системне місце над панеллю (iOS 26).
    private func setAccessory(_ v: UIView?) {
        if let pad {
            #if compiler(>=6.2)
            if #available(iOS 26.0, *) { pad.bottomAccessory = v.map { UITabAccessory(contentView: $0) } }
            #endif
            return
        }
        accessoryBox.contentView.subviews.forEach { $0.removeFromSuperview() }
        if let v {
            v.frame = accessoryBox.contentView.bounds
            v.autoresizingMask = [.flexibleWidth, .flexibleHeight]
            accessoryBox.contentView.addSubview(v)
        }
        accessoryBox.isHidden = v == nil || barHidden
        showAccessory(glass?.isCompact != true)
        updateInsets()
    }

    // MARK: — 156-а: квартира в заголовку

    /// Квартира — назва під заголовком; дві й більше квартир з цим видом — меню на заголовку (як «Фото» й «Файли»):
    /// квартири (поточна з галочкою), «Усі квартири», «Додати квартиру». Квартира одна — звичайний заголовок.
    private func titleView(_ r: SiteRoute, title: String) -> UIView? {
        guard !r.sub.isEmpty else { return nil }
        var menu: UIMenu?
        if r.places.count > 1 {
            let ps = r.places.map { p in
                UIAction(title: p.name, state: p.on ? .on : .off) { [weak self] _ in
                    if !p.on { UISelectionFeedbackGenerator().selectionChanged(); self?.host.place(p.id) }
                }
            }
            var more: [UIMenuElement] = []
            if !r.pmAll.isEmpty { more.append(UIAction(title: r.pmAll, image: UIImage(systemName: "square.grid.2x2")) { [weak self] _ in self?.host.go("home") }) }
            if !r.pmAdd.isEmpty { more.append(UIAction(title: r.pmAdd, image: UIImage(systemName: "plus")) { [weak self] _ in self?.host.go("add-place") }) }
            menu = UIMenu(title: r.pmLbl, children: [UIMenu(options: .displayInline, children: ps), UIMenu(options: .displayInline, children: more)])
        }
        return TitleButton.make(title: title, sub: r.sub, menu: menu)
    }

    // MARK: — 156-а: лист вводу показань

    private func openSheet() {
        guard sheet == nil else { return }
        let tabRoot = rootVC(current)?.view
        // під листом — знімок сторінки, з якої відкрили (сам сайт переїжджає в лист)
        if let root = tabRoot, placeholder == nil, let snap = host.webView.snapshotView(afterScreenUpdates: false) {
            snap.frame = host.webView.frame
            snap.autoresizingMask = [.flexibleWidth, .flexibleHeight]
            root.addSubview(snap)
            placeholder = snap
        }
        let s = SheetController()
        s.presentationController?.delegate = self
        sheet = s
        attachWeb(to: s.content.view)
        setBarHidden(false)
        presentTop(s)
    }

    private func configureSheet(_ s: SheetController, _ r: SiteRoute) {
        let item = s.content.navigationItem
        item.title = r.title
        item.titleView = r.sub.isEmpty ? nil : TitleButton.make(title: r.title, sub: r.sub, menu: nil)
        switch r.lb {
        case "back":
            let b = UIBarButtonItem(image: UIImage(systemName: "chevron.backward"), primaryAction: UIAction { [weak self] _ in self?.host.back() })
            b.accessibilityLabel = r.back.isEmpty ? L10n.back : r.back
            item.leftBarButtonItem = b
        default:
            item.leftBarButtonItem = UIBarButtonItem(title: r.cancel.isEmpty ? L10n.cancel : r.cancel, primaryAction: UIAction { [weak self] _ in self?.host.cancel() })
        }
        if r.rb.isEmpty {
            item.rightBarButtonItem = nil
        } else {
            let close = r.rbk == "close"
            let b = UIBarButtonItem(title: r.rb, primaryAction: UIAction { [weak self] _ in
                UIImpactFeedbackGenerator(style: .light).impactOccurred()
                if close { self?.host.close() } else { self?.host.act() }
            })
            b.style = .done
            #if compiler(>=6.2)
            if #available(iOS 26.0, *) { b.style = .prominent }   // iOS 26: головна дія панелі — заповнена кнопка (HIG)
            #endif
            item.rightBarButtonItem = b
        }
        s.isModalInPresentation = r.dirty
    }

    /// Сайт пішов з екрана вводу (зберегли, скасували) — лист з’їжджає зі знімком, сайт уже під ним у вкладці.
    private func closeSheet() {
        guard let s = sheet else { return }
        sheet = nil
        if let snap = host.webView.snapshotView(afterScreenUpdates: false) {
            snap.frame = host.webView.frame
            s.content.view.addSubview(snap)
        }
        s.dismiss(animated: true)
    }

    /// Свайп униз без введеного — лист уже закрито: сайт — назад у вкладку (під знімком, поки сайт не перейде), і «Скасувати».
    func presentationControllerDidDismiss(_ pc: UIPresentationController) {
        guard let s = sheet, pc.presentedViewController === s else { return }
        sheet = nil
        attachWeb(to: rootVC(current)?.view)
        if let p = placeholder { p.superview?.bringSubviewToFront(p) }
        host.cancel()
        DispatchQueue.main.asyncAfter(deadline: .now() + 1.5) { [weak self] in if self?.sheet == nil { self?.dropPlaceholder() } }
    }

    /// Свайп униз, а в листі вже є цифри — питає сайт (те саме питання, що «Скасувати й вийти»).
    func presentationControllerDidAttemptToDismiss(_ pc: UIPresentationController) {
        host.cancel()
    }

    private func dropPlaceholder() {
        placeholder?.removeFromSuperview()
        placeholder = nil
    }

    // MARK: —

    /// Екран вкладки: на iPhone він один на всі вкладки, на iPad — свій у кожної.
    private func rootVC(_ i: Int) -> UIViewController? {
        guard !navs.isEmpty else { return nil }
        return navs[min(i, navs.count - 1)].viewControllers.first
    }

    private func setBarHidden(_ hidden: Bool) {
        if let pad {
            if #available(iOS 18.0, *) {
                if pad.isTabBarHidden != hidden { pad.setTabBarHidden(hidden, animated: true) }
            } else if pad.tabBar.isHidden != hidden {
                pad.tabBar.isHidden = hidden
            }
            return
        }
        guard let bar = glass, barHidden != hidden else { return }
        barHidden = hidden
        bar.isUserInteractionEnabled = !hidden
        bar.accessibilityElementsHidden = hidden
        accessoryBox.isHidden = hidden || accessoryKey.isEmpty
        showAccessory(true)
        bar.setCompact(false, animated: false)
        // з’їжджає за нижній край (а не гасне: прозорість ламає скло)
        UIView.animate(withDuration: 0.25) { bar.transform = hidden ? CGAffineTransform(translationX: 0, y: 160) : .identity }
        updateInsets()
    }

    /// Один WKWebView переїжджає у вибрану вкладку чи в лист (стан сайту — той самий).
    private func attachWeb(to target: UIView?) {
        guard let target else { return }
        let web = host.webView
        if web.superview === target { return }
        web.removeFromSuperview()
        web.translatesAutoresizingMaskIntoConstraints = false
        target.addSubview(web)
        // iPhone: сторінка — до самого низу, під плаваючими вкладками (209-а); лист вводу й iPad — до безпечної зони, як були
        let under = glass != nil && navs.contains { $0.viewControllers.first?.view === target }
        NSLayoutConstraint.activate([
            web.topAnchor.constraint(equalTo: target.safeAreaLayoutGuide.topAnchor),
            web.leadingAnchor.constraint(equalTo: target.leadingAnchor),
            web.trailingAnchor.constraint(equalTo: target.trailingAnchor),
            web.bottomAnchor.constraint(equalTo: under ? target.bottomAnchor : target.safeAreaLayoutGuide.bottomAnchor),
        ])
    }

    private func presentTop(_ vc: UIViewController) {
        var top: UIViewController = self
        while let p = top.presentedViewController, !p.isBeingDismissed { top = p }
        top.present(vc, animated: true)
    }
}

/// 156-а: лист знизу для вводу й передачі показань — своя панель навігації («Скасувати» / «‹» зліва, головна кнопка справа),
/// смужка-ручка, свайп униз = «Скасувати».
final class SheetController: UINavigationController {
    let content = UIViewController()

    init() {
        super.init(rootViewController: content)
        modalPresentationStyle = .pageSheet
        content.view.backgroundColor = UIColor(named: "Housing")
        content.navigationItem.largeTitleDisplayMode = .never
        view.backgroundColor = UIColor(named: "Housing")
        if let sp = sheetPresentationController {
            sp.detents = [.large()]
            sp.prefersGrabberVisible = true
        }
    }

    required init?(coder: NSCoder) { fatalError("init(coder:) is not supported") }
}

/// 156-а: заголовок з назвою квартири під ним; з меню — шеврон ⌄ і вибір квартири одним дотиком (pull-down, як у «Фото» і «Файлах»).
enum TitleButton {
    static func make(title: String, sub: String, menu: UIMenu?) -> UIButton {
        var c = UIButton.Configuration.plain()
        var ta = AttributeContainer()
        ta.uiKit.font = UIFont.preferredFont(forTextStyle: .headline)
        ta.uiKit.foregroundColor = UIColor.label
        c.attributedTitle = AttributedString(title, attributes: ta)
        var sa = AttributeContainer()
        sa.uiKit.font = UIFont.preferredFont(forTextStyle: .caption1)
        sa.uiKit.foregroundColor = UIColor.secondaryLabel
        c.attributedSubtitle = AttributedString(sub, attributes: sa)
        c.titleAlignment = .center
        c.titleLineBreakMode = .byTruncatingTail
        c.subtitleLineBreakMode = .byTruncatingTail
        c.contentInsets = NSDirectionalEdgeInsets(top: 2, leading: 4, bottom: 2, trailing: 4)
        if menu != nil {
            c.image = UIImage(systemName: "chevron.down.circle.fill",
                              withConfiguration: UIImage.SymbolConfiguration(pointSize: 13, weight: .semibold))
            c.imagePlacement = .trailing
            c.imagePadding = 6
            c.baseForegroundColor = .secondaryLabel
        }
        let b = UIButton(configuration: c)
        b.accessibilityLabel = title + ", " + sub
        if let menu {
            b.menu = menu
            b.showsMenuAsPrimaryAction = true
        } else {
            b.isUserInteractionEnabled = false
            b.accessibilityTraits = .header
        }
        return b
    }
}

/// 157-а: вміст плашки над вкладками — значок виду, «Світло — до 3 грудня», праворуч «Внести». Уся плашка — одна кнопка.
final class WindowAccessoryView: UIControl {
    var onTap: (() -> Void)?

    init(kind: String, text: String, sub: String, go: String) {
        super.init(frame: .zero)
        let icon = UIImageView(image: UIImage(systemName: MeterKind.symbol(kind)))
        icon.tintColor = UIColor(MeterKind.color(kind))
        icon.preferredSymbolConfiguration = UIImage.SymbolConfiguration(textStyle: .body)
        icon.setContentHuggingPriority(.required, for: .horizontal)
        let label = UILabel()
        label.text = text
        label.font = .preferredFont(forTextStyle: .subheadline)
        label.adjustsFontForContentSizeCategory = true
        label.lineBreakMode = .byTruncatingTail
        label.setContentCompressionResistancePriority(.defaultLow, for: .horizontal)
        let action = UILabel()
        action.text = go
        action.font = UIFont.preferredFont(forTextStyle: .subheadline).withTraits(.traitBold)
        action.adjustsFontForContentSizeCategory = true
        action.textColor = UIColor(named: "AccentColor") ?? .systemBlue
        action.setContentHuggingPriority(.required, for: .horizontal)
        action.setContentCompressionResistancePriority(.required, for: .horizontal)
        let texts = UIStackView(arrangedSubviews: [label])
        texts.axis = .vertical
        texts.spacing = 0
        if !sub.isEmpty {
            let sl = UILabel()
            sl.text = sub
            sl.font = .preferredFont(forTextStyle: .caption1)
            sl.adjustsFontForContentSizeCategory = true
            sl.textColor = .secondaryLabel
            sl.lineBreakMode = .byTruncatingTail
            texts.addArrangedSubview(sl)
        }
        texts.setContentCompressionResistancePriority(.defaultLow, for: .horizontal)
        let stack = UIStackView(arrangedSubviews: [icon, texts, action])
        stack.axis = .horizontal
        stack.alignment = .center
        stack.spacing = 10
        stack.isUserInteractionEnabled = false
        stack.translatesAutoresizingMaskIntoConstraints = false
        addSubview(stack)
        NSLayoutConstraint.activate([
            stack.leadingAnchor.constraint(equalTo: leadingAnchor, constant: 16),
            stack.trailingAnchor.constraint(equalTo: trailingAnchor, constant: -16),
            stack.centerYAnchor.constraint(equalTo: centerYAnchor),
        ])
        isAccessibilityElement = true
        accessibilityTraits = .button
        accessibilityLabel = sub.isEmpty ? text : text + ", " + sub
        accessibilityHint = go
        addTarget(self, action: #selector(tapped), for: .touchUpInside)
    }

    required init?(coder: NSCoder) { fatalError("init(coder:) is not supported") }

    @objc private func tapped() { onTap?() }

    override var isHighlighted: Bool { didSet { alpha = isHighlighted ? 0.6 : 1 } }
}

private extension UIColor {
    /// «#111827» з теми сайту.
    convenience init?(siteHex: String) {
        let h = siteHex.hasPrefix("#") ? String(siteHex.dropFirst()) : siteHex
        guard h.count == 6, let v = Int(h, radix: 16) else { return nil }
        self.init(red: CGFloat((v >> 16) & 0xFF) / 255, green: CGFloat((v >> 8) & 0xFF) / 255, blue: CGFloat(v & 0xFF) / 255, alpha: 1)
    }
}

private extension UIFont {
    func withTraits(_ t: UIFontDescriptor.SymbolicTraits) -> UIFont {
        guard let d = fontDescriptor.withSymbolicTraits(t) else { return self }
        return UIFont(descriptor: d, size: 0)
    }
}

/// SwiftUI ↔ UIKit: корінь застосунку.
struct RootView: UIViewControllerRepresentable {
    func makeUIViewController(context: Context) -> MainTabController { MainTabController() }
    func updateUIViewController(_ vc: MainTabController, context: Context) {}
}
