import UIKit

/// 209-а (власник 23.12: «нижний таб бар при скролле должен уменьшаться и быть на прозрачном фоне, как в инстаграме»): вкладки iPhone — своя
/// плаваюча капсула над сторінкою. Чому не системна UITabBar: у iOS 26 вона при гортанні згортається в ОДИН значок (щоб перейти в іншу вкладку,
/// треба два дотики), в Instagram лишаються всі — капсула лише нижча й вужча, підписи ховаються. Матеріал — «рідке скло» (iOS 26),
/// раніше — системне розмиття; «Зменшити прозорість» система робить непрозорим сама. VoiceOver — «панель вкладок», «вибрано»;
/// великий текст — довге натискання показує вкладку великою (Large Content Viewer).
@MainActor
final class GlassTabBar: UIView {
    struct Item { let title: String; let symbol: String }

    static let fullHeight: CGFloat = 62
    static let compactHeight: CGFloat = 48   // дотик ≥ 44

    var onSelect: ((Int) -> Void)?
    private(set) var isCompact = false

    private let glass = UIVisualEffectView(effect: GlassTabBar.material())
    private var buttons: [TabButton] = []
    private var widthC: NSLayoutConstraint?
    private var heightC: NSLayoutConstraint?
    private var fitWidth: CGFloat = 0

    init(items: [Item]) {
        super.init(frame: .zero)
        translatesAutoresizingMaskIntoConstraints = false
        layer.shadowColor = UIColor.black.cgColor
        if #unavailable(iOS 26.0) { layer.shadowOpacity = 0.16 }   // у «скла» iOS 26 тінь своя
        layer.shadowRadius = 14
        layer.shadowOffset = CGSize(width: 0, height: 6)

        glass.translatesAutoresizingMaskIntoConstraints = false
        addSubview(glass)
        GlassTabBar.roundCapsule(glass)

        let row = UIStackView()
        row.axis = .horizontal
        row.distribution = .fillEqually
        row.alignment = .fill
        row.translatesAutoresizingMaskIntoConstraints = false
        glass.contentView.addSubview(row)
        for (i, item) in items.enumerated() {
            let b = TabButton(item: item)
            b.addAction(UIAction { [weak self] _ in self?.onSelect?(i) }, for: .touchUpInside)
            buttons.append(b)
            row.addArrangedSubview(b)
        }

        let w = widthAnchor.constraint(equalToConstant: 320), h = heightAnchor.constraint(equalToConstant: GlassTabBar.fullHeight)
        widthC = w
        heightC = h
        NSLayoutConstraint.activate([
            w, h,
            glass.topAnchor.constraint(equalTo: topAnchor),
            glass.bottomAnchor.constraint(equalTo: bottomAnchor),
            glass.leadingAnchor.constraint(equalTo: leadingAnchor),
            glass.trailingAnchor.constraint(equalTo: trailingAnchor),
            row.topAnchor.constraint(equalTo: glass.contentView.topAnchor),
            row.bottomAnchor.constraint(equalTo: glass.contentView.bottomAnchor),
            row.leadingAnchor.constraint(equalTo: glass.contentView.leadingAnchor, constant: 6),
            row.trailingAnchor.constraint(equalTo: glass.contentView.trailingAnchor, constant: -6),
        ])
        isAccessibilityElement = false
        accessibilityContainerType = .semanticGroup
        accessibilityTraits = .tabBar
        addInteraction(UILargeContentViewerInteraction(delegate: nil))
        select(0)
    }

    required init?(coder: NSCoder) { fatalError("init(coder:) is not supported") }

    override func layoutSubviews() {
        super.layoutSubviews()
        layer.shadowPath = UIBezierPath(roundedRect: bounds, cornerRadius: bounds.height / 2).cgPath
        if #unavailable(iOS 26.0) { glass.layer.cornerRadius = bounds.height / 2 }
    }

    /// Ширина екрана: повна капсула — з полями 16, мала — вужча.
    func fit(width: CGFloat) {
        guard width > 0, abs(width - fitWidth) > 0.5 else { return }
        fitWidth = width
        widthC?.constant = barWidth(isCompact)
    }

    private func barWidth(_ compact: Bool) -> CGFloat {
        compact ? min(fitWidth - 96, 292) : min(fitWidth - 32, 440)
    }

    func select(_ i: Int) {
        for (k, b) in buttons.enumerated() { b.isSelected = k == i }
    }

    /// Мала (гортають униз) / повна (угору, верх сторінки, інший екран).
    func setCompact(_ on: Bool, animated: Bool = true) {
        guard on != isCompact else { return }
        isCompact = on
        superview?.layoutIfNeeded()
        widthC?.constant = barWidth(on)
        heightC?.constant = on ? GlassTabBar.compactHeight : GlassTabBar.fullHeight
        let apply = {
            for b in self.buttons { b.setCompact(on) }
            self.superview?.layoutIfNeeded()
        }
        guard animated, !UIAccessibility.isReduceMotionEnabled else { apply(); return }
        UIView.animate(withDuration: 0.36, delay: 0, usingSpringWithDamping: 0.86, initialSpringVelocity: 0,
                       options: [.beginFromCurrentState, .allowUserInteraction], animations: apply)
    }

    /// «Рідке скло» iOS 26, раніше — ультратонке розмиття.
    static func material() -> UIVisualEffect {
        #if compiler(>=6.2)
        if #available(iOS 26.0, *) { return UIGlassEffect() }
        #endif
        return UIBlurEffect(style: .systemUltraThinMaterial)
    }

    /// Капсула: у скла iOS 26 — cornerConfiguration (layer.cornerRadius воно не слухає), раніше — радіус шару (layoutSubviews).
    static func roundCapsule(_ v: UIVisualEffectView) {
        #if compiler(>=6.2)
        if #available(iOS 26.0, *) {
            v.cornerConfiguration = .capsule()
            return
        }
        #endif
        v.clipsToBounds = true
        v.layer.cornerCurve = .continuous
    }
}

/// Одна вкладка: значок (у вибраної — на плашці, кольором застосунку) і підпис; у малій капсулі — лише значок по центру.
@MainActor
private final class TabButton: UIControl {
    private let icon = UIImageView()
    private let label = UILabel()
    private let pill = UIView()
    private let item: GlassTabBar.Item
    private var iconY: NSLayoutConstraint?

    init(item: GlassTabBar.Item) {
        self.item = item
        super.init(frame: .zero)
        pill.translatesAutoresizingMaskIntoConstraints = false
        pill.isUserInteractionEnabled = false
        pill.layer.cornerRadius = 15
        pill.layer.cornerCurve = .continuous
        icon.translatesAutoresizingMaskIntoConstraints = false
        icon.contentMode = .center
        icon.preferredSymbolConfiguration = UIImage.SymbolConfiguration(pointSize: 18, weight: .medium)
        label.translatesAutoresizingMaskIntoConstraints = false
        label.text = item.title
        label.textAlignment = .center
        label.adjustsFontSizeToFitWidth = true
        label.minimumScaleFactor = 0.85
        addSubview(pill)
        addSubview(icon)
        addSubview(label)
        let y = icon.centerYAnchor.constraint(equalTo: centerYAnchor, constant: TabButton.fullY)
        iconY = y
        NSLayoutConstraint.activate([
            y,
            icon.centerXAnchor.constraint(equalTo: centerXAnchor),
            pill.centerXAnchor.constraint(equalTo: icon.centerXAnchor),
            pill.centerYAnchor.constraint(equalTo: icon.centerYAnchor),
            pill.widthAnchor.constraint(equalToConstant: 52),
            pill.heightAnchor.constraint(equalToConstant: 30),
            // від верху, а не від низу: у нижчій капсулі підпис не наїжджає на значок — лише гасне
            label.topAnchor.constraint(equalTo: topAnchor, constant: 40),
            label.leadingAnchor.constraint(equalTo: leadingAnchor, constant: 1),
            label.trailingAnchor.constraint(equalTo: trailingAnchor, constant: -1),
        ])
        isAccessibilityElement = true
        accessibilityLabel = item.title
        showsLargeContentViewer = true
        largeContentTitle = item.title
        largeContentImage = UIImage(systemName: item.symbol)
        paint()
    }

    required init?(coder: NSCoder) { fatalError("init(coder:) is not supported") }

    private static let fullY: CGFloat = -9

    override var isSelected: Bool { didSet { paint() } }
    override var isHighlighted: Bool { didSet { alpha = isHighlighted ? 0.55 : 1 } }

    private func paint() {
        let tint = isSelected ? (UIColor(named: "AccentColor") ?? .systemBlue) : UIColor.label
        icon.image = (isSelected ? UIImage(systemName: item.symbol + ".fill") : nil) ?? UIImage(systemName: item.symbol)
        icon.tintColor = tint
        label.textColor = tint
        label.font = .systemFont(ofSize: 11, weight: isSelected ? .semibold : .medium)
        pill.backgroundColor = isSelected ? UIColor.label.withAlphaComponent(0.1) : .clear
        accessibilityTraits = isSelected ? [.button, .selected] : .button
    }

    func setCompact(_ on: Bool) {
        iconY?.constant = on ? 0 : TabButton.fullY
        label.alpha = on ? 0 : 1
        setNeedsLayout()
    }
}
